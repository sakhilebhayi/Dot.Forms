<?php

namespace Tests\Feature;

use App\Livewire\Forms\Builder;
use App\Livewire\Forms\Index;
use App\Models\Form;
use App\Models\FormField;
use App\Models\FormSubmission;
use App\Models\User;
use App\Services\FormSubmissionIntegrationDispatcher;
use App\Services\FormTemplateService;
use App\Support\FieldTypes;
use App\Support\FormBuilderText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * EA-9: the fixes for what the independent re-score reproduced.
 */
class Ea9RescoreFixesTest extends TestCase
{
    use RefreshDatabase;

    private function form(User $owner, array $settings = []): Form
    {
        return Form::query()->create([
            'team_id' => $owner->currentTeam->id, 'user_id' => $owner->id, 'title' => 'Intake', 'slug' => 'intake-'.uniqid(),
            'settings' => $settings, 'is_published' => false,
        ]);
    }

    private function field(Form $form, string $type, string $label, array $options = [], array $rules = []): FormField
    {
        return $form->fields()->create([
            'type' => $type, 'label' => $label, 'options' => $options + ['field_key' => (string) Str::uuid()],
            'validation_rules' => $rules, 'order' => $form->fields()->count() + 1,
        ]);
    }

    public function test_a_stale_tab_cannot_delete_what_another_editor_added(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $this->field($form, 'text', 'Name');

        $tabA = Livewire::actingAs($owner)->test(Builder::class, ['team' => $owner->currentTeam, 'form' => $form->fresh()]);
        $tabB = Livewire::actingAs($owner)->test(Builder::class, ['team' => $owner->currentTeam, 'form' => $form->fresh()]);

        $tabA->call('addField', 'email')->call('saveDraft');
        $this->assertSame(2, $form->fields()->count());

        // Tab B still holds one field. Its save must be refused, not delete the field tab A added.
        $tabB->set('title', 'Renamed in a stale tab')->call('saveDraft');

        $this->assertSame(2, $form->fresh()->fields()->count());
        $this->assertSame('Intake', $form->fresh()->title);
    }

    public function test_a_template_keeps_matrix_rows_and_formulas_and_drops_per_form_state(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner, ['close_at' => '2020-01-01 00:00:00', 'limit_responses' => 1, 'quiz_answer_key' => ['1' => 'A'], 'confirmation_message' => 'Thanks']);
        $this->field($form, 'matrix', 'Rate us', ['rows' => ['Speed', 'Price'], 'choices' => ['Good', 'Bad']]);
        $this->field($form, 'calculated', 'Total', ['formula' => '1+1']);

        $service = app(FormTemplateService::class);
        $payload = $service->payloadFromForm($form->fresh());
        $copy = $service->instantiate($payload, $owner->currentTeam, $owner);

        $matrix = $copy->fields()->where('type', 'matrix')->first();
        $this->assertSame(['Speed', 'Price'], $matrix->options['rows']);
        $this->assertSame('1+1', $copy->fields()->where('type', 'calculated')->first()->options['formula']);
        $this->assertSame('Thanks', $copy->settings['confirmation_message']);
        foreach (['close_at', 'limit_responses', 'quiz_answer_key'] as $key) {
            $this->assertArrayNotHasKey($key, $copy->settings, "$key belongs to the source form and must not travel");
        }
    }

    public function test_two_fields_with_the_same_label_both_reach_the_webhook(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $a = $this->field($form, 'text', 'Name');
        $b = $this->field($form, 'text', 'Name');
        $submission = new FormSubmission(['data' => [$a->id => 'Ann', $b->id => 'Bob']]);

        $dispatcher = app(FormSubmissionIntegrationDispatcher::class);
        $method = new \ReflectionMethod($dispatcher, 'resolvedData');
        $resolved = $method->invoke($dispatcher, $form->load('fields'), $submission);

        $this->assertSame(['Ann', 'Bob'], array_values($resolved));
    }

    public function test_a_required_checkbox_must_be_ticked(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $field = $this->field($form, 'checkbox', 'I confirm', [], ['required']);
        $rules = FieldTypes::publicRules($field);

        $this->assertTrue(Validator::make(['answers' => [$field->id => false]], $rules)->fails());
        $this->assertFalse(Validator::make(['answers' => [$field->id => true]], $rules)->fails());
    }

    public function test_an_empty_form_cannot_be_published(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);

        Livewire::actingAs($owner)->test(Builder::class, ['team' => $owner->currentTeam, 'form' => $form])->call('publish');

        $this->assertFalse((bool) $form->fresh()->is_published);
    }

    public function test_a_view_of_the_public_form_does_not_change_when_the_form_was_last_edited(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $this->field($form, 'text', 'Name');
        $form->forceFill(['is_published' => true, 'updated_at' => now()->subDay()])->save();
        $before = $form->fresh()->updated_at;

        $this->get(route('forms.public', $form->slug))->assertOk();

        $this->assertSame(1, (int) $form->fresh()->views_count);
        $this->assertEquals($before, $form->fresh()->updated_at);
    }

    public function test_a_duplicate_starts_with_no_traffic(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $form->forceFill(['views_count' => 500, 'starts_count' => 200, 'current_version' => 7])->save();

        Livewire::actingAs($owner)->test(Index::class, ['team' => $owner->currentTeam])->call('duplicateForm', $form->id);

        $copy = Form::query()->where('title', 'Intake Copy')->first();
        $this->assertSame(0, (int) $copy->views_count);
        $this->assertSame(0, (int) $copy->starts_count);
        $this->assertSame(1, (int) $copy->current_version);
    }

    public function test_css_escapes_and_image_set_cannot_slip_an_outside_fetch_past_the_filter(): void
    {
        $css = '@\\69mport "https://evil.example/a.css"; a{background:u\\72l(https://evil.example/p.png)} b{background-image:image-set("https://evil.example/x.png" 1x)} c{content:src("https://evil.example/y")}';
        $clean = FormBuilderText::customCss($css);

        $this->assertStringNotContainsString('evil.example', $clean);
    }

    public function test_changing_the_access_password_locks_a_session_that_had_unlocked(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner, ['access_password_hash' => Hash::make('first-pass')]);
        $this->field($form, 'text', 'Name');
        $form->forceFill(['is_published' => true])->save();

        $session = ['dotforms-unlocked-'.$form->id => hash('sha256', $form->settings['access_password_hash'])];
        $this->withSession($session)->get(route('forms.public', $form->slug))->assertOk()->assertDontSee('password', false);

        $settings = $form->settings;
        $settings['access_password_hash'] = Hash::make('second-pass');
        $form->forceFill(['settings' => $settings])->save();
        Cache::flush();

        $this->withSession($session)->get(route('forms.public', $form->slug))->assertOk()->assertSee('password', false);
    }
}
