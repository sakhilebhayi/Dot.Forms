<?php

namespace Tests\Feature;

use App\Livewire\Forms\ApprovalChain;
use App\Livewire\Forms\Builder;
use App\Models\Form;
use App\Models\FormApprovalStep;
use App\Models\User;
use App\Services\FormTemplateService;
use App\Support\FormTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Approval chains A4 (docs/programme/APPROVAL_CHAINS_PLAN.md, section 5): the leave application, expense claim and purchase
 * request templates suggest a 2-step chain. A template can't know the people, so the steps come blank, the builder says so,
 * and the form can't be published until every step names someone.
 */
class ApprovalChainTemplateTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->withPersonalTeam()->create();
    }

    private function fromTemplate(string $slug): Form
    {
        $this->actingAs($this->owner)
            ->post(route('teams.forms.templates.library.use', [$this->owner->currentTeam, $slug]))
            ->assertRedirect();

        return Form::query()->latest('id')->firstOrFail();
    }

    public function test_the_three_approval_templates_suggest_two_blank_steps(): void
    {
        $expected = [
            'leave-application' => ['Line manager', 'Owner'],
            'expense-claim' => ['Line manager', 'Finance'],
            'purchase-request' => ['Line manager', 'Finance'],
        ];

        foreach ($expected as $slug => $labels) {
            $form = $this->fromTemplate($slug);
            $steps = $form->approvalSteps()->get();

            $this->assertSame($labels, $steps->pluck('label')->all(), $slug);
            $this->assertSame([[], []], $steps->pluck('approver_ids')->all(), $slug.': a template never names people');
            $this->assertFalse((bool) $form->is_published);
        }

        // Every other template still makes a form with the single stamp.
        $form = $this->fromTemplate('exit-interview');
        $this->assertSame(0, $form->approvalSteps()->count());
    }

    public function test_the_builder_says_the_steps_need_people_and_publishing_waits_for_them(): void
    {
        $form = $this->fromTemplate('purchase-request');
        $team = $this->owner->currentTeam;

        Livewire::actingAs($this->owner)->test(ApprovalChain::class, ['team' => $team, 'form' => $form])
            ->assertSee('Choose who approves each step');

        Livewire::actingAs($this->owner)->test(Builder::class, ['team' => $team, 'form' => $form])
            ->call('publish')
            ->assertSee('Choose who approves');
        $this->assertFalse((bool) $form->fresh()->is_published);

        // Saving the chain without people is refused, as before.
        Livewire::actingAs($this->owner)->test(ApprovalChain::class, ['team' => $team, 'form' => $form])
            ->call('save')->assertHasErrors(['steps.0.approver_ids']);

        $manager = User::factory()->create();
        $team->users()->attach($manager, ['role' => 'editor']);
        $finance = User::factory()->create();
        $team->users()->attach($finance, ['role' => 'editor']);

        Livewire::actingAs($this->owner->fresh())->test(ApprovalChain::class, ['team' => $team->fresh(), 'form' => $form])
            ->set('steps.0.approver_ids', [$manager->id])
            ->set('steps.1.approver_ids', [$finance->id])
            ->call('save')->assertHasNoErrors();

        Livewire::actingAs($this->owner)->test(Builder::class, ['team' => $team, 'form' => $form->fresh()])
            ->call('publish');
        $this->assertTrue((bool) $form->fresh()->is_published);
    }

    public function test_removing_the_suggested_chain_lets_the_form_publish_with_the_single_stamp(): void
    {
        $form = $this->fromTemplate('leave-application');

        Livewire::actingAs($this->owner)->test(ApprovalChain::class, ['team' => $this->owner->currentTeam, 'form' => $form])
            ->call('removeChain')->assertHasNoErrors();
        $this->assertSame(0, $form->approvalSteps()->count());

        Livewire::actingAs($this->owner)->test(Builder::class, ['team' => $this->owner->currentTeam, 'form' => $form->fresh()])
            ->call('publish');
        $this->assertTrue((bool) $form->fresh()->is_published);
    }

    public function test_the_preview_names_the_suggested_steps(): void
    {
        $this->actingAs($this->owner)
            ->get(route('teams.forms.templates.library', [$this->owner->currentTeam, 'expense-claim']))
            ->assertOk()
            ->assertSee('Suggests approval in 2 steps: Line manager, then Finance', false);
    }

    public function test_a_form_saved_as_a_company_template_carries_its_step_labels_but_never_its_people(): void
    {
        $person = User::factory()->create();
        $this->owner->currentTeam->users()->attach($person, ['role' => 'editor']);
        $form = Form::query()->create(['team_id' => $this->owner->currentTeam->id, 'user_id' => $this->owner->id, 'title' => 'Travel request', 'slug' => 'travel-'.uniqid(), 'settings' => []]);
        FormApprovalStep::factory()->create(['form_id' => $form->id, 'position' => 1, 'label' => 'Head of department', 'approver_ids' => [$person->id]]);

        $payload = app(FormTemplateService::class)->payloadFromForm($form);
        $this->assertSame(['Head of department'], $payload['approval_steps']);

        $copy = app(FormTemplateService::class)->instantiate($payload, $this->owner->currentTeam, $this->owner);
        $this->assertSame([[]], $copy->approvalSteps()->pluck('approver_ids')->all());
    }

    public function test_a_payload_cannot_smuggle_people_or_too_many_steps(): void
    {
        $payload = FormTemplates::find('purchase-request');
        $payload['approval_steps'] = [
            ['label' => 'Boss', 'approver_ids' => [999]],
            str_repeat('x', 200), '', 'Three', 'Four', 'Five', 'Six', 'Seven',
        ];

        $form = app(FormTemplateService::class)->instantiate($payload, $this->owner->currentTeam, $this->owner);
        $steps = $form->approvalSteps()->get();

        $this->assertCount(FormApprovalStep::MAX_STEPS, $steps);
        $this->assertSame('Boss', $steps[0]->label);
        $this->assertSame(60, mb_strlen($steps[1]->label));
        $this->assertSame([], $steps[0]->approver_ids);
    }
}
