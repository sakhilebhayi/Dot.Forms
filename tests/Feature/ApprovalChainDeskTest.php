<?php

namespace Tests\Feature;

use App\Livewire\Forms\ApprovalChain;
use App\Livewire\Forms\PublicView;
use App\Livewire\Forms\Submissions;
use App\Models\Form;
use App\Models\FormApprovalStep;
use App\Models\FormSubmission;
use App\Models\SubmissionApproval;
use App\Models\User;
use App\Services\ApprovalChainRunner;
use App\Support\FieldTypes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Approval chains A2 (docs/programme/APPROVAL_CHAINS_PLAN.md): copies decided step by step on the desk. Order is
 * enforced on the server, a rejection needs a reason and ends the chain, nobody approves their own copy, one person
 * decides one step, the chain is fixed per copy, and the stamp is set when the chain ends.
 */
class ApprovalChainDeskTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    private User $finance;

    private User $deputy;

    private Form $form;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->manager = $this->member('viewer');
        $this->finance = $this->member('editor');
        $this->deputy = $this->member('editor');

        $this->form = Form::query()->create([
            'team_id' => $this->owner->currentTeam->id,
            'user_id' => $this->owner->id,
            'title' => 'Purchase request',
            'slug' => 'purchase-'.uniqid(),
            'settings' => [],
            'is_published' => true,
        ]);
        $this->form->fields()->create(['type' => 'text', 'label' => 'Item', 'options' => ['field_key' => 'item'], 'validation_rules' => FieldTypes::storedRules('text'), 'order' => 1]);
        FormApprovalStep::factory()->create(['form_id' => $this->form->id, 'position' => 1, 'label' => 'Line manager', 'approver_ids' => [$this->manager->id]]);
        FormApprovalStep::factory()->create(['form_id' => $this->form->id, 'position' => 2, 'label' => 'Finance', 'approver_ids' => [$this->finance->id, $this->deputy->id]]);
    }

    private function member(string $role): User
    {
        $user = User::factory()->create();
        $this->owner->currentTeam->users()->attach($user, ['role' => $role]);
        $user->forceFill(['current_team_id' => $this->owner->currentTeam->id])->save();

        return $user->fresh();
    }

    private function copy(?User $sender = null): FormSubmission
    {
        $copy = FormSubmission::query()->create(['form_id' => $this->form->id, 'user_id' => $sender?->id, 'data' => ['1' => 'Laptop'], 'submitted_at' => now(), 'status' => 'new']);
        app(ApprovalChainRunner::class)->start($copy);

        return $copy->fresh();
    }

    private function desk(User $as): Testable
    {
        return Livewire::actingAs($as->fresh())->test(Submissions::class, ['team' => $this->owner->currentTeam->fresh(), 'form' => $this->form->fresh()]);
    }

    public function test_a_copy_that_comes_in_gets_the_chain_as_it_stands(): void
    {
        $item = $this->form->fields()->first();
        Livewire::test(PublicView::class, ['slug' => $this->form->slug])->set('answers.'.$item->id, 'Laptop')->call('submit')->assertHasNoErrors();

        $copy = FormSubmission::query()->sole();
        $steps = SubmissionApproval::query()->where('form_submission_id', $copy->id)->orderBy('position')->get();
        $this->assertSame(['Line manager', 'Finance'], $steps->pluck('label')->all());
        $this->assertSame([[$this->manager->id], [$this->finance->id, $this->deputy->id]], $steps->pluck('approver_ids')->all());
        $this->assertNull($copy->decision);

        // Changing the form's chain later moves nobody's approval on this copy.
        FormApprovalStep::query()->where('position', 1)->update(['label' => 'Somebody else']);
        $this->assertSame('Line manager', SubmissionApproval::query()->where('position', 1)->value('label'));
    }

    public function test_a_form_without_a_chain_keeps_the_single_stamp(): void
    {
        FormApprovalStep::query()->delete();
        $copy = $this->copy();

        $this->assertSame(0, SubmissionApproval::query()->count());
        $this->desk($this->owner)->call('decide', $copy->id, 'approved');
        $this->assertSame('approved', $copy->fresh()->decision);
    }

    public function test_the_chain_runs_in_order_and_stamps_the_copy_at_the_end(): void
    {
        $copy = $this->copy();

        // Finance cannot go first.
        $this->desk($this->finance)->call('approveStep', $copy->id)->assertForbidden();

        $this->desk($this->manager)->call('approveStep', $copy->id)->assertHasNoErrors();
        $this->assertNull($copy->fresh()->decision);
        $this->assertDatabaseHas('submission_approvals', ['form_submission_id' => $copy->id, 'position' => 1, 'decision' => 'approved', 'decided_by' => $this->manager->id]);

        // Either person on the Finance step may decide it.
        $this->desk($this->deputy)->call('approveStep', $copy->id)->assertHasNoErrors();

        $copy->refresh();
        $this->assertSame('approved', $copy->decision);
        $this->assertSame($this->deputy->id, (int) $copy->decided_by);
        $this->assertNotNull($copy->decided_at);
        $this->assertDatabaseHas('form_audit_events', ['form_id' => $this->form->id, 'action' => 'approval.decided']);

        // Nothing is left to decide.
        $this->desk($this->finance)->call('approveStep', $copy->id)->assertForbidden();
    }

    public function test_a_rejection_needs_a_reason_and_ends_the_chain(): void
    {
        $copy = $this->copy();

        $this->desk($this->manager)->set('rejectReason', '  ')->call('rejectStep', $copy->id)->assertHasErrors(['rejectReason']);
        $this->assertNull(SubmissionApproval::query()->where('position', 1)->value('decision'));

        $this->desk($this->manager)->set('rejectReason', 'Not in this year\'s budget.')->call('rejectStep', $copy->id)->assertHasNoErrors();

        $copy->refresh();
        $this->assertSame('rejected', $copy->decision);
        $this->assertSame('Not in this year\'s budget.', SubmissionApproval::query()->where('position', 1)->value('reason'));

        // Finance never gets a turn.
        $this->desk($this->finance)->call('approveStep', $copy->id)->assertForbidden();
        $this->assertNull(SubmissionApproval::query()->where('position', 2)->value('decision'));
    }

    public function test_nobody_approves_their_own_copy(): void
    {
        $copy = $this->copy($this->manager);

        $this->desk($this->manager)->call('approveStep', $copy->id)->assertForbidden();
        $this->assertNull(SubmissionApproval::query()->where('position', 1)->value('decision'));
    }

    public function test_someone_who_manages_copies_but_is_not_on_the_step_cannot_decide_it(): void
    {
        $copy = $this->copy();

        // The team owner manages every copy, but the chain names the manager.
        $this->desk($this->owner)->call('approveStep', $copy->id)->assertForbidden();
        // And the single stamp is closed on a copy with a chain.
        $this->desk($this->owner)->call('decide', $copy->id, 'approved')->assertForbidden();

        $this->assertNull($copy->fresh()->decision);
    }

    public function test_one_person_decides_one_step_even_if_named_twice_later(): void
    {
        $copy = $this->copy();
        $this->desk($this->manager)->call('approveStep', $copy->id);

        // The snapshot is edited directly to put the manager on step 2 as well: still refused.
        SubmissionApproval::query()->where('form_submission_id', $copy->id)->where('position', 2)->update(['approver_ids' => json_encode([$this->manager->id])]);
        $this->desk($this->manager)->call('approveStep', $copy->id)->assertForbidden();
    }

    public function test_the_decider_may_undo_while_the_next_step_is_open(): void
    {
        $copy = $this->copy();
        $this->desk($this->manager)->call('approveStep', $copy->id);

        // Someone else may not undo it.
        $this->desk($this->finance)->call('undoStep', $copy->id)->assertForbidden();

        $this->desk($this->manager)->call('undoStep', $copy->id)->assertHasNoErrors();
        $this->assertNull(SubmissionApproval::query()->where('position', 1)->value('decision'));
        $this->assertDatabaseHas('form_audit_events', ['action' => 'approval.undone']);

        // Once Finance has decided, the manager's step is settled.
        $this->desk($this->manager)->call('approveStep', $copy->id);
        $this->desk($this->finance)->call('approveStep', $copy->id);
        $this->desk($this->manager)->call('undoStep', $copy->id)->assertForbidden();

        // The last decision can be undone, which lifts the stamp.
        $this->desk($this->finance)->call('undoStep', $copy->id)->assertHasNoErrors();
        $this->assertNull($copy->fresh()->decision);
    }

    public function test_undoing_a_rejection_reopens_the_chain_at_that_step(): void
    {
        $copy = $this->copy();
        $this->desk($this->manager)->set('rejectReason', 'Wrong supplier.')->call('rejectStep', $copy->id);

        $this->desk($this->manager)->call('undoStep', $copy->id)->assertHasNoErrors();

        $this->assertNull($copy->fresh()->decision);
        $this->desk($this->manager)->call('approveStep', $copy->id)->assertHasNoErrors();
    }

    public function test_an_approver_who_left_the_team_is_replaced_by_the_forms_owner(): void
    {
        $copy = $this->copy();
        $this->owner->currentTeam->users()->detach($this->manager->id);

        $this->desk($this->owner)->assertSee('waits for an approver', false);

        // An editor may not choose who approves.
        $this->desk($this->finance)->call('replaceStepApprovers', $copy->id, [$this->finance->id])->assertForbidden();

        // Someone already on another step of this copy may not take it.
        $this->desk($this->owner)->call('replaceStepApprovers', $copy->id, [$this->finance->id])->assertHasErrors(['replaceApprovers']);

        $stand = $this->member('viewer');
        $this->desk($this->owner)->call('replaceStepApprovers', $copy->id, [$stand->id])->assertHasNoErrors();
        $this->assertSame([$stand->id], SubmissionApproval::query()->where('position', 1)->sole()->approver_ids);
        $this->assertDatabaseHas('form_audit_events', ['action' => 'approval.reassigned']);

        $this->desk($stand)->call('approveStep', $copy->id)->assertHasNoErrors();
    }

    public function test_a_removed_approver_cannot_decide(): void
    {
        $copy = $this->copy();
        $page = $this->desk($this->manager);
        $this->owner->currentTeam->users()->detach($this->manager->id);
        $this->actingAs($this->manager->fresh());

        $page->call('approveStep', $copy->id)->assertForbidden();
        $this->assertNull(SubmissionApproval::query()->where('position', 1)->value('decision'));
    }

    public function test_waiting_for_me_lists_only_copies_at_my_step(): void
    {
        $first = $this->copy();
        $second = $this->copy();
        $this->desk($this->manager)->call('approveStep', $first->id);

        $this->desk($this->manager)->set('statusFilter', 'mine')
            ->assertSee('FRM-'.str_pad((string) $this->form->id, 3, '0', STR_PAD_LEFT).'/'.$second->id)
            ->assertDontSee('FRM-'.str_pad((string) $this->form->id, 3, '0', STR_PAD_LEFT).'/'.$first->id);

        $this->desk($this->deputy)->set('statusFilter', 'mine')
            ->assertSee('FRM-'.str_pad((string) $this->form->id, 3, '0', STR_PAD_LEFT).'/'.$first->id)
            ->assertDontSee('FRM-'.str_pad((string) $this->form->id, 3, '0', STR_PAD_LEFT).'/'.$second->id);
    }

    public function test_another_team_cannot_decide_or_see_the_chain(): void
    {
        $copy = $this->copy();
        $stranger = User::factory()->withPersonalTeam()->create();

        Livewire::actingAs($stranger)->test(Submissions::class, ['team' => $this->owner->currentTeam, 'form' => $this->form])->assertForbidden();
        $this->assertNull(SubmissionApproval::query()->where('position', 1)->value('decision'));
        $this->assertNull($copy->fresh()->decision);
    }

    public function test_the_editor_refuses_naming_someone_outside_the_team(): void
    {
        $stranger = User::factory()->withPersonalTeam()->create();

        Livewire::actingAs($this->owner)->test(ApprovalChain::class, ['team' => $this->owner->currentTeam, 'form' => $this->form])
            ->set('steps.0.approver_ids', [$stranger->id])
            ->call('save')
            ->assertHasErrors(['steps.0.approver_ids']);
    }

    public function test_the_replace_picker_leaves_out_people_already_on_another_step(): void
    {
        $copy = $this->copy();
        $this->owner->currentTeam->users()->detach($this->manager->id);

        $html = $this->desk($this->owner)->call('viewSubmission', $copy->id)->html();
        preg_match('/<select id="ac-replace".*?<\/select>/s', $html, $picker);

        $this->assertNotEmpty($picker);
        $this->assertStringNotContainsString('value="'.$this->finance->id.'"', $picker[0]);
        $this->assertStringNotContainsString('value="'.$this->deputy->id.'"', $picker[0]);
        $this->assertStringContainsString('value="'.$this->owner->id.'"', $picker[0]);
    }
}
