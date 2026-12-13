<?php

namespace Tests\Feature;

use App\Livewire\Forms\Templates;
use App\Models\Form;
use App\Models\FormTemplate;
use App\Models\User;
use App\Services\FormTemplateService;
use App\Services\TemplatePreview;
use App\Support\FieldTypes;
use App\Support\FormTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Connected template library T5 in Forms: find a template, see it as the form it makes before anything is made, start
 * from the preview, and find the templates you last used again. Never across companies.
 */
class TemplateDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->actingAs($this->owner);
    }

    private function viewer(): User
    {
        $viewer = User::factory()->withPersonalTeam()->create();
        $this->owner->currentTeam->users()->attach($viewer, ['role' => 'viewer']);

        return $viewer;
    }

    public function test_the_preview_is_the_form_use_it_makes_and_makes_nothing(): void
    {
        $team = $this->owner->currentTeam;
        $template = FormTemplates::find('leave-application');

        $page = $this->get(route('teams.forms.templates.library', [$team, 'leave-application']))->assertOk()
            ->assertSee('Leave application')
            ->assertSee('Master template · Human resources')
            ->assertSee('Employee full name')
            ->assertSee('A starting point, not legal advice.')
            ->assertSee('Asked only when “Leave type” is Sick.', false)
            ->assertSee('<fieldset class="cb-preview__fields" disabled>', false)
            ->assertSee('Start from it');

        // The labels shown are exactly the fields "Use it" saves, in order.
        $saved = array_column(app(FormTemplateService::class)->fieldRows($template), 'label');
        $page->assertSeeInOrder($saved);
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $this->assertSame(0, Form::query()->count());
    }

    public function test_starting_from_the_preview_drafts_the_form_and_remembers_it(): void
    {
        $team = $this->owner->currentTeam;

        $this->post(route('teams.forms.templates.library.use', [$team, 'customer-enquiry']))->assertRedirect();

        $form = Form::query()->sole();
        $this->assertFalse((bool) $form->is_published);
        $this->assertSame(count(app(FormTemplateService::class)->fieldRows(FormTemplates::find('customer-enquiry'))), $form->fields()->count());

        Livewire::test(Templates::class, ['team' => $team])->assertSeeInOrder(['Recently used', FormTemplates::find('customer-enquiry')['name'], 'Human resources']);
    }

    public function test_an_unpublished_or_unknown_template_is_not_found(): void
    {
        $team = $this->owner->currentTeam;
        $this->get(route('teams.forms.templates.library', [$team, 'no-such-form']))->assertNotFound();
        $this->post(route('teams.forms.templates.library.use', [$team, 'no-such-form']))->assertNotFound();
    }

    public function test_a_company_template_previews_only_inside_its_company(): void
    {
        $team = $this->owner->currentTeam;
        $template = FormTemplate::query()->create(['team_id' => $team->id, 'name' => 'Site visit', 'description' => 'Who came and why.', 'created_by' => $this->owner->id,
            'payload' => ['name' => 'Site visit', 'fields' => [['key' => 'who', 'type' => 'text', 'label' => 'Visitor name', 'required' => true]]]]);

        $this->get(route('teams.forms.templates.company', [$team, $template]))->assertOk()
            ->assertSee($team->name."'s own template")->assertSee('Visitor name');

        $other = User::factory()->withPersonalTeam()->create();
        $this->actingAs($other);
        $this->get(route('teams.forms.templates.company', [$team, $template]))->assertForbidden();
        $this->get(route('teams.forms.templates.company', [$other->currentTeam, $template]))->assertNotFound();
        $this->post(route('teams.forms.templates.company.use', [$other->currentTeam, $template]))->assertNotFound();
        $this->assertSame(0, Form::query()->count());
    }

    public function test_a_viewer_may_preview_but_not_start(): void
    {
        $team = $this->owner->currentTeam;
        $this->actingAs($this->viewer());

        $this->get(route('teams.forms.templates.library', [$team, 'leave-application']))->assertOk()->assertDontSee('Start from it');
        $this->post(route('teams.forms.templates.library.use', [$team, 'leave-application']))->assertForbidden();
    }

    public function test_finding_a_template_by_its_name_group_or_a_question(): void
    {
        $team = $this->owner->currentTeam;

        Livewire::test(Templates::class, ['team' => $team])
            ->set('search', 'leave')->assertSee('Leave application')->assertDontSee('Customer enquiry')
            ->set('search', 'doctor')->assertSee('Leave application')
            ->set('search', 'human resources')->assertSee('Leave application')
            ->set('search', 'zzzz nothing')->assertSee('No template matches “zzzz nothing”', false)->assertSee('Clear the search')
            ->set('search', '')->assertSee('Customer enquiry');
    }

    public function test_recently_used_follows_the_person_and_the_company_and_drops_what_went_away(): void
    {
        $team = $this->owner->currentTeam;
        $template = FormTemplate::query()->create(['team_id' => $team->id, 'name' => 'Site visit', 'created_by' => $this->owner->id,
            'payload' => ['name' => 'Site visit', 'fields' => []]]);

        Livewire::test(Templates::class, ['team' => $team])->call('useTemplate', 'leave-application');
        Livewire::test(Templates::class, ['team' => $team])->call('useTeamTemplate', $template->id);
        $this->assertSame(2, DB::table('form_template_uses')->count());

        Livewire::test(Templates::class, ['team' => $team])->assertSeeInOrder(['Recently used', 'Site visit', 'Leave application']);

        // Someone else in the company has their own list.
        $editor = User::factory()->withPersonalTeam()->create();
        $team->users()->attach($editor, ['role' => 'editor']);
        $this->actingAs($editor);
        Livewire::test(Templates::class, ['team' => $team])->assertDontSee('Recently used');

        // A removed company template leaves the list.
        $this->actingAs($this->owner);
        session()->forget('status'); // the "Drafted from your …" note names it too
        $template->delete();
        Livewire::test(Templates::class, ['team' => $team])->assertSee('Recently used')->assertDontSee('Site visit');
    }

    public function test_every_published_template_previews(): void
    {
        $team = $this->owner->currentTeam;

        foreach (array_keys(FormTemplates::published()) as $slug) {
            $this->get(route('teams.forms.templates.library', [$team, $slug]))->assertOk();
        }

        // A two-page template shows where its second page starts, not a numbered "Page break" question.
        $this->get(route('teams.forms.templates.library', [$team, 'job-application']))
            ->assertSee('<span>Page 2</span>', false)->assertDontSee('Page break');
    }

    public function test_a_company_template_holding_every_field_type_previews(): void
    {
        $team = $this->owner->currentTeam;
        $fields = array_map(fn (string $type) => ['key' => $type, 'type' => $type, 'label' => 'The '.$type.' field', 'choices' => ['One', 'Two']], FieldTypes::ALL);
        $template = FormTemplate::query()->create(['team_id' => $team->id, 'name' => 'Everything', 'created_by' => $this->owner->id,
            'payload' => ['name' => 'Everything', 'fields' => $fields]]);

        $page = $this->get(route('teams.forms.templates.company', [$team, $template]))->assertOk();
        foreach (FieldTypes::ALL as $type) {
            if ($type !== 'hidden' && FieldTypes::collectsAnswer($type)) {
                $page->assertSee('The '.$type.' field');
            }
        }
        $page->assertDontSee('The hidden field');
    }

    public function test_the_preview_service_skips_hidden_fields_and_numbers_only_questions(): void
    {
        $fields = app(TemplatePreview::class)->fields(['fields' => [
            ['key' => 'h', 'type' => 'heading', 'label' => 'About you'],
            ['key' => 'a', 'type' => 'text', 'label' => 'Name'],
            ['key' => 's', 'type' => 'hidden', 'label' => 'Source', 'default_value' => 'web'],
            ['key' => 'b', 'type' => 'yesno', 'label' => 'Returning?'],
            ['key' => 'c', 'type' => 'textarea', 'label' => 'Why', 'visibility' => ['logic' => 'any', 'rules' => [
                ['trigger_field_key' => 'b', 'operator' => 'equals', 'value' => 'Yes'], ['trigger_field_key' => 'a', 'operator' => 'empty']]]],
            ['key' => 'x', 'type' => 'no-such-type', 'label' => 'Gone'],
        ]]);

        $this->assertSame(['About you', 'Name', 'Returning?', 'Why'], array_map(fn ($f) => $f['field']->label, $fields));
        $this->assertSame([null, 1, 2, 3], array_column($fields, 'number'));
        $this->assertSame('Asked only when “Returning?” is Yes or “Name” is left empty.', $fields[3]['when']);
    }
}
