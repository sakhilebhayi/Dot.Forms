<?php

namespace Tests\Feature;

use App\Livewire\Forms\ApprovalChain;
use App\Models\Form;
use App\Models\FormApprovalStep;
use App\Models\FormAuditEvent;
use App\Models\FormUserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Approval chains A1 (docs/programme/APPROVAL_CHAINS_PLAN.md): the chain editor in the builder's settings. Only the
 * people who may hand out form roles may set the chain; approvers are named members of the form's team; a person sits
 * on one step only; a form with no chain keeps the single stamp.
 */
class ApprovalChainEditorTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Form $form;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->form = Form::query()->create([
            'team_id' => $this->owner->currentTeam->id,
            'user_id' => $this->owner->id,
            'title' => 'Purchase request',
            'slug' => 'purchase-'.uniqid(),
            'settings' => [],
            'is_published' => false,
        ]);
    }

    private function member(string $role = 'editor', ?User $of = null): User
    {
        $of ??= $this->owner;
        $user = User::factory()->create();
        $of->currentTeam->users()->attach($user, ['role' => $role]);
        $user->forceFill(['current_team_id' => $of->currentTeam->id])->save();

        return $user;
    }

    private function editor(): Testable
    {
        return Livewire::actingAs($this->owner)->test(ApprovalChain::class, ['team' => $this->owner->currentTeam, 'form' => $this->form]);
    }

    public function test_a_form_starts_with_the_single_stamp_and_no_chain(): void
    {
        $this->editor()
            ->assertSee('Approval')
            ->assertSee('One approve or reject stamp per copy')
            ->assertSet('steps', []);

        $this->assertSame(0, FormApprovalStep::count());
    }

    public function test_the_owner_saves_a_two_step_chain_in_order(): void
    {
        $manager = $this->member();
        $finance = $this->member();
        $deputy = $this->member();

        $this->editor()
            ->call('addStep')->set('steps.0.label', 'Line manager')->set('steps.0.approver_ids', [$manager->id])
            ->call('addStep')->set('steps.1.label', 'Finance')->set('steps.1.approver_ids', [$finance->id, $deputy->id])
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Approval chain saved: 2 steps.');

        $steps = $this->form->approvalSteps()->get();
        $this->assertSame([1, 2], $steps->pluck('position')->all());
        $this->assertSame(['Line manager', 'Finance'], $steps->pluck('label')->all());
        $this->assertSame([[$manager->id], [$finance->id, $deputy->id]], $steps->pluck('approver_ids')->all());
        $this->assertDatabaseHas('form_audit_events', ['form_id' => $this->form->id, 'action' => 'approval.chain_saved']);

        // It reloads as it was saved.
        Livewire::actingAs($this->owner)->test(ApprovalChain::class, ['team' => $this->owner->currentTeam, 'form' => $this->form->fresh()])
            ->assertSet('steps.1.label', 'Finance')
            ->assertSet('steps.1.approver_ids', [$finance->id, $deputy->id]);
    }

    public function test_steps_move_up_and_down_and_the_saved_order_follows(): void
    {
        $a = $this->member();
        $b = $this->member();

        $this->editor()
            ->call('addStep')->set('steps.0.label', 'First')->set('steps.0.approver_ids', [$a->id])
            ->call('addStep')->set('steps.1.label', 'Second')->set('steps.1.approver_ids', [$b->id])
            ->call('moveStepDown', 0)
            ->assertSet('steps.0.label', 'Second')
            ->call('moveStepUp', 1)
            ->assertSet('steps.0.label', 'First')
            ->call('moveStepDown', 0)
            ->call('save')->assertHasNoErrors();

        $this->assertSame(['Second', 'First'], $this->form->approvalSteps()->pluck('label')->all());
    }

    public function test_the_chain_refuses_what_it_cannot_run(): void
    {
        $a = $this->member();
        $outsider = User::factory()->withPersonalTeam()->create();

        // A step needs a label and someone to decide it.
        $this->editor()->call('addStep')->call('save')
            ->assertHasErrors(['steps.0.label', 'steps.0.approver_ids']);

        // Only members of the form's team.
        $this->editor()->call('addStep')->set('steps.0.label', 'Check')->set('steps.0.approver_ids', [$outsider->id])->call('save')
            ->assertHasErrors(['steps.0.approver_ids']);

        // A person sits on one step only, or the chain could never finish.
        $this->editor()
            ->call('addStep')->set('steps.0.label', 'One')->set('steps.0.approver_ids', [$a->id])
            ->call('addStep')->set('steps.1.label', 'Two')->set('steps.1.approver_ids', [$a->id])
            ->call('save')
            ->assertHasErrors(['steps.1.approver_ids']);

        // At most five people on a step.
        $six = collect(range(1, 6))->map(fn () => $this->member()->id)->all();
        $this->editor()->call('addStep')->set('steps.0.label', 'Many')->set('steps.0.approver_ids', $six)->call('save')
            ->assertHasErrors(['steps.0.approver_ids']);

        $this->assertSame(0, FormApprovalStep::count());
    }

    public function test_someone_already_on_a_step_is_not_offered_for_another(): void
    {
        $a = $this->member();
        $a->forceFill(['name' => 'Sipho Manager'])->save();
        $b = $this->member();
        $b->forceFill(['name' => 'Lerato Finance'])->save();

        $this->editor()
            ->call('addStep')->set('steps.0.label', 'One')->call('addApprover', 0, $a->id)
            ->call('addStep')
            ->assertSeeHtml('<option value="'.$b->id.'">Lerato Finance</option>')
            ->assertDontSeeHtml('<option value="'.$a->id.'">Sipho Manager</option>');
    }

    public function test_no_more_than_five_steps(): void
    {
        $editor = $this->editor();
        foreach (range(1, 6) as $i) {
            $editor->call('addStep');
        }

        $editor->assertCount('steps', FormApprovalStep::MAX_STEPS);
    }

    public function test_removing_the_chain_goes_back_to_the_single_stamp(): void
    {
        $a = $this->member();
        FormApprovalStep::factory()->create(['form_id' => $this->form->id, 'position' => 1, 'label' => 'Owner', 'approver_ids' => [$a->id]]);

        $this->editor()->assertSet('steps.0.label', 'Owner')
            ->call('removeChain')
            ->assertSet('steps', [])
            ->assertSee('One approve or reject stamp per copy');

        $this->assertSame(0, FormApprovalStep::count());
        $this->assertDatabaseHas('form_audit_events', ['form_id' => $this->form->id, 'action' => 'approval.chain_removed']);
    }

    public function test_an_editor_sees_the_chain_but_cannot_change_it(): void
    {
        $editor = $this->member('editor');
        FormUserRole::query()->create(['form_id' => $this->form->id, 'user_id' => $editor->id, 'role' => 'editor']);
        FormApprovalStep::factory()->create(['form_id' => $this->form->id, 'position' => 1, 'label' => 'Owner', 'approver_ids' => [$this->owner->id]]);

        Livewire::actingAs($editor)->test(ApprovalChain::class, ['team' => $this->owner->currentTeam, 'form' => $this->form])
            ->assertSee('Owner')
            ->assertSee('Only the form\'s owner can change who approves.', false)
            ->assertDontSee('Save the chain')
            ->call('addStep')->assertForbidden();

        Livewire::actingAs($editor)->test(ApprovalChain::class, ['team' => $this->owner->currentTeam, 'form' => $this->form])
            ->set('steps.0.approver_ids', [$editor->id])
            ->call('save')->assertForbidden();

        $this->assertSame([[$this->owner->id]], $this->form->approvalSteps()->pluck('approver_ids')->all());
    }

    public function test_a_form_owner_role_may_set_the_chain(): void
    {
        $formOwner = $this->member('editor');
        FormUserRole::query()->create(['form_id' => $this->form->id, 'user_id' => $formOwner->id, 'role' => 'owner']);

        Livewire::actingAs($formOwner)->test(ApprovalChain::class, ['team' => $this->owner->currentTeam, 'form' => $this->form])
            ->call('addStep')->set('steps.0.label', 'Owner')->set('steps.0.approver_ids', [$this->owner->id])
            ->call('save')->assertHasNoErrors();

        $this->assertSame(1, $this->form->approvalSteps()->count());
    }

    public function test_another_team_cannot_open_or_change_the_chain(): void
    {
        $stranger = User::factory()->withPersonalTeam()->create();

        Livewire::actingAs($stranger)->test(ApprovalChain::class, ['team' => $this->owner->currentTeam, 'form' => $this->form])
            ->assertForbidden();

        // Their own team in the URL, this team's form: refused too.
        Livewire::actingAs($stranger)->test(ApprovalChain::class, ['team' => $stranger->currentTeam, 'form' => $this->form])
            ->assertStatus(404);

        $this->assertSame(0, FormApprovalStep::count());
        $this->assertSame(0, FormAuditEvent::query()->where('action', 'like', 'approval.%')->count());
    }

    public function test_a_member_removed_from_the_team_loses_the_editor_on_the_next_request(): void
    {
        $formOwner = $this->member('editor');
        FormUserRole::query()->create(['form_id' => $this->form->id, 'user_id' => $formOwner->id, 'role' => 'owner']);

        $page = Livewire::actingAs($formOwner)->test(ApprovalChain::class, ['team' => $this->owner->currentTeam, 'form' => $this->form]);
        $this->owner->currentTeam->users()->detach($formOwner->id);
        $this->actingAs($formOwner->fresh());

        $page->call('addStep')->assertForbidden();
    }
}
