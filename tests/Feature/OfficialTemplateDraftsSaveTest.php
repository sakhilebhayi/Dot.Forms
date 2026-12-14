<?php

namespace Tests\Feature;

use App\Livewire\Forms\Builder;
use App\Models\User;
use App\Services\FormFieldVisibilityEvaluator;
use App\Services\FormTemplateService;
use App\Support\FormTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * T7 (connected template library QA): a draft made from any official template can be saved in the builder. Templates use
 * every operator the visibility evaluator knows ("show this question when the rating is below 4"); the builder's save
 * check once allowed only three of them, so drafts from the exit interview, client satisfaction and purchase request
 * templates could never be saved and nothing on the page said why.
 */
class OfficialTemplateDraftsSaveTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_draft_from_every_official_template_saves_in_the_builder(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $team = $owner->currentTeam;
        $this->actingAs($owner);

        foreach (FormTemplates::all() as $key => $payload) {
            $form = app(FormTemplateService::class)->instantiate($payload, $team, $owner);

            Livewire::test(Builder::class, ['team' => $team, 'form' => $form])
                ->set('title', $payload['name'].' (ours)')
                ->call('saveDraft')
                ->assertHasNoErrors();

            $this->assertSame($payload['name'].' (ours)', $form->refresh()->title, "$key: the draft was not saved");
        }
    }

    public function test_the_single_rule_accepts_every_operator_the_evaluator_knows(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $team = $owner->currentTeam;
        $this->actingAs($owner);
        $form = app(FormTemplateService::class)->instantiate(FormTemplates::find('client-satisfaction'), $team, $owner);

        foreach (FormFieldVisibilityEvaluator::OPERATORS as $operator) {
            Livewire::test(Builder::class, ['team' => $team, 'form' => $form])
                ->set('fields.2.visibility_rule.operator', $operator)
                ->call('saveDraft')
                ->assertHasNoErrors();
        }

        Livewire::test(Builder::class, ['team' => $team, 'form' => $form])
            ->set('fields.2.visibility_rule.operator', 'drop_table')
            ->call('saveDraft')
            ->assertHasErrors('fields.2.visibility_rule.operator');
    }
}
