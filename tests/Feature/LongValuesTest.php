<?php

namespace Tests\Feature;

use App\Actions\Forms\CreateBlankForm;
use App\Livewire\Forms\Builder;
use App\Livewire\Forms\PublicView;
use App\Models\Form;
use App\Models\FormSubmission;
use App\Models\User;
use App\Services\FormTemplateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** SQLite keeps text of any length; MariaDB refuses what does not fit its column. Whatever a screen accepts has to fit. */
class LongValuesTest extends TestCase
{
    use RefreshDatabase;

    private function form(User $owner, string $title = 'Intake'): Form
    {
        return Form::query()->create([
            'team_id' => $owner->currentTeam->id, 'user_id' => $owner->id, 'title' => $title, 'slug' => 'intake-'.uniqid(), 'settings' => [], 'is_published' => true,
        ]);
    }

    public function test_a_long_web_address_and_description_are_saved_and_copied_to_a_template(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $url = 'https://example.com/hook?key='.str_repeat('a', 1900);
        $description = str_repeat('Tell us about your work. ', 400);

        Livewire::actingAs($owner)->test(Builder::class, ['team' => $owner->currentTeam, 'form' => $form])
            ->set('description', $description)->set('settings.webhook_url', $url)
            ->set('templateName', 'Long one')->call('saveAsTemplate')->assertHasNoErrors();

        $this->assertSame($url, $form->integrations()->firstOrFail()->url);
        $this->assertSame(trim($description), trim((string) $form->fresh()->description));
        $this->assertDatabaseHas('form_templates', ['name' => 'Long one']);
    }

    public function test_two_forms_may_have_the_same_very_long_title(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $title = str_repeat('a', 255);

        foreach ([app(CreateBlankForm::class)->uniqueSlug($title), app(CreateBlankForm::class)->uniqueSlug($title)] as $slug) {
            $this->assertLessThanOrEqual(255, strlen($slug));
        }
        $first = app(FormTemplateService::class)->instantiate(['name' => $title, 'fields' => []], $owner->currentTeam, $owner);
        $second = app(FormTemplateService::class)->instantiate(['name' => $title, 'fields' => []], $owner->currentTeam, $owner);

        $this->assertNotSame($first->slug, $second->slug);
        $this->assertLessThanOrEqual(255, strlen($second->slug));
    }

    public function test_a_long_answer_in_any_alphabet_is_kept_and_found(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $fields = collect(range(1, 5))->map(fn (int $n) => $form->fields()->create([
            'type' => 'textarea', 'label' => "Answer {$n}", 'options' => ['field_key' => "a{$n}"], 'validation_rules' => [], 'order' => $n,
        ]));
        $answer = str_repeat('😀', 4900).' 名前';

        $page = Livewire::test(PublicView::class, ['slug' => $form->slug]);
        $fields->each(fn ($field) => $page->set('answers.'.$field->id, $answer));
        $page->call('submit')->assertHasNoErrors();

        $copy = FormSubmission::query()->firstOrFail();
        $this->assertSame($answer, $copy->data[$fields->first()->id]);
        $this->assertGreaterThan(65535, strlen((string) $copy->search_text));
    }
}
