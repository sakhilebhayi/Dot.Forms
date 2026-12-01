<?php

namespace Tests\Feature;

use App\Actions\Jetstream\DeleteTeam;
use App\Exports\FormSubmissionsExport;
use App\Livewire\Forms\Builder;
use App\Livewire\Forms\People;
use App\Livewire\Forms\PublicView;
use App\Livewire\Forms\Submissions;
use App\Models\Form;
use App\Models\FormAuditEvent;
use App\Models\FormSubmission;
use App\Models\User;
use App\Services\FormSubmissionIntegrationDispatcher;
use App\Support\Retention;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-3: respondents' personal data under POPIA. */
class Ea3PopiaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
    }

    private function form(User $owner, array $settings = []): Form
    {
        $form = Form::query()->create([
            'team_id' => $owner->currentTeam->id, 'user_id' => $owner->id,
            'title' => 'Intake', 'slug' => 'intake-'.uniqid(), 'settings' => $settings, 'is_published' => true,
        ]);
        $form->fields()->create(['type' => 'text', 'label' => 'Email', 'options' => ['field_key' => 'e'], 'validation_rules' => [], 'order' => 1]);
        $form->fields()->create(['type' => 'file', 'label' => 'CV', 'options' => ['field_key' => 'f'], 'validation_rules' => [], 'order' => 2]);

        return $form->fresh('fields');
    }

    private function copyWithFile(Form $form, string $email, ?\DateTimeInterface $at = null): FormSubmission
    {
        [$email_field, $file] = $form->fields->values()->all();
        $path = 'respondent-files/'.$form->id.'/'.uniqid().'.pdf';
        Storage::disk('local')->put($path, '%PDF');

        return FormSubmission::query()->create([
            'form_id' => $form->id, 'submitted_at' => $at ?? now(),
            'data' => [$email_field->id => $email, $file->id => $path],
            'ip_address' => '196.21.4.17', 'user_agent' => 'Mozilla/5.0 Test',
        ]);
    }

    public function test_consent_is_recorded_with_its_wording(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner, ['consent_required' => true, 'consent_label' => 'I agree to recruitment processing']);

        Livewire::test(PublicView::class, ['slug' => $form->slug])
            ->set('answers.'.$form->fields->first()->id, 'a@example.test')
            ->set('consentAccepted', true)
            ->call('submit')
            ->assertHasNoErrors();

        $copy = FormSubmission::query()->firstOrFail();
        $this->assertNotNull($copy->consent_at);
        $this->assertSame('I agree to recruitment processing', $copy->consent_text);
    }

    public function test_the_public_form_says_who_receives_answers_and_what_else_is_recorded(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner, ['retention_days' => 90, 'privacy_url' => 'https://example.test/privacy']);

        Livewire::test(PublicView::class, ['slug' => $form->slug])
            ->assertSee($owner->currentTeam->name.' receives your answers')
            ->assertSee('your IP address and your browser')
            ->assertSee('deleted after 90 days')
            ->assertSee('https://example.test/privacy');
    }

    public function test_retention_deletes_old_copies_with_their_files_and_reduces_device_details(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner, ['retention_days' => 30]);
        $old = $this->copyWithFile($form, 'old@example.test', now()->subDays(40));
        $oldPath = collect($old->data)->last();
        $middle = $this->copyWithFile($form, 'mid@example.test', now()->subDays(20));
        $keepForm = $this->form($owner); // no retention set
        $aging = $this->copyWithFile($keepForm, 'aging@example.test', now()->subDays(45));

        Retention::apply($form, throttled: false);
        Retention::apply($keepForm, throttled: false);

        $this->assertNull(FormSubmission::query()->find($old->id));
        Storage::disk('local')->assertMissing($oldPath);
        $this->assertNotNull(FormSubmission::query()->find($middle->id));
        $this->assertSame('196.21.4.17', $middle->fresh()->ip_address, 'younger than 30 days: kept in full');

        $aging->refresh();
        $this->assertSame('196.21.4.0/24', $aging->ip_address);
        $this->assertNull($aging->user_agent);
        $this->assertTrue(FormAuditEvent::query()->where('action', 'retention.applied')->exists());
    }

    public function test_deleting_copies_forms_and_teams_deletes_their_files(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $copy = $this->copyWithFile($form, 'x@example.test');
        $path = collect($copy->data)->last();

        $this->actingAs($owner);
        Livewire::test(Submissions::class, ['team' => $owner->currentTeam, 'form' => $form])
            ->set('selectedSubmissionIds', [$copy->id])
            ->call('deleteSelected');
        Storage::disk('local')->assertMissing($path);
        $this->assertTrue(FormAuditEvent::query()->where('action', 'copies.deleted')->exists());

        $second = $this->copyWithFile($form, 'y@example.test');
        $form->delete();
        Storage::disk('local')->assertMissing(collect($second->data)->last());

        $other = $this->form($owner);
        $third = $this->copyWithFile($other, 'z@example.test');
        app(DeleteTeam::class)->delete($owner->currentTeam);
        Storage::disk('local')->assertMissing(collect($third->data)->last());
        $this->assertSame(0, FormSubmission::query()->count());
    }

    public function test_an_owner_finds_exports_and_erases_one_persons_copies_across_forms(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $a = $this->form($owner);
        $b = $this->form($owner);
        $mine1 = $this->copyWithFile($a, 'thandi@example.test');
        $mine2 = $this->copyWithFile($b, 'Thandi@Example.test');
        $someoneElse = $this->copyWithFile($a, 'sipho@example.test');

        $stranger = User::factory()->withPersonalTeam()->create();
        $strangerForm = $this->form($stranger);
        $notOurs = $this->copyWithFile($strangerForm, 'thandi@example.test');

        $this->actingAs($owner);
        $page = Livewire::test(People::class, ['team' => $owner->currentTeam])
            ->set('term', 'thandi@example.test')
            ->assertSee('2 copies mention');

        $page->call('export')->assertFileDownloaded();

        $page->call('erase')->assertHasErrors('confirmErase');
        $page->set('confirmErase', 'ERASE')->call('erase')->assertHasNoErrors();

        $this->assertNull(FormSubmission::query()->find($mine1->id));
        $this->assertNull(FormSubmission::query()->find($mine2->id));
        $this->assertNotNull(FormSubmission::query()->find($someoneElse->id));
        $this->assertNotNull(FormSubmission::query()->find($notOurs->id), 'another company\'s copy is never touched');
        Storage::disk('local')->assertMissing(collect($mine1->data)->last());

        $this->assertEqualsCanonicalizing(['person.exported', 'person.erased'], FormAuditEvent::query()->pluck('action')->all());
    }

    public function test_only_the_owner_or_an_administrator_opens_respondents_data(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $editor = User::factory()->create();
        $owner->currentTeam->users()->attach($editor, ['role' => 'editor']);
        $editor->forceFill(['current_team_id' => $owner->currentTeam->id])->save();

        $this->actingAs($editor);
        Livewire::test(People::class, ['team' => $owner->currentTeam])->assertForbidden();
    }

    public function test_exports_never_contain_a_live_formula(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        FormSubmission::query()->create([
            'form_id' => $form->id, 'submitted_at' => now(),
            'data' => [$form->fields->first()->id => '=HYPERLINK("http://evil.test","click")'],
        ]);

        $rows = (new FormSubmissionsExport($form->fresh('fields'), [$form->fields->first()->id]))->array();

        $this->assertSame('\'=HYPERLINK("http://evil.test","click")', end($rows[0]));
    }

    public function test_device_details_reach_integrations_only_when_the_owner_chose_so(): void
    {
        Http::fake();
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $form->integrations()->create(['type' => 'webhook', 'url' => 'https://1.1.1.1/hook', 'status' => 'active', 'proposed_by' => $owner->id]);
        $copy = $this->copyWithFile($form, 'p@example.test');

        app(FormSubmissionIntegrationDispatcher::class)->dispatch($form->fresh(), $copy);
        Http::assertSent(fn ($request) => $request['submission']['ip_address'] === null && $request['submission']['user_agent'] === null);
    }

    public function test_custom_css_cannot_call_outside_servers(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);

        $this->actingAs($owner);
        Livewire::test(Builder::class, ['team' => $owner->currentTeam, 'form' => $form])
            ->set('settings.custom_css', '.cb-doc { background: url("https://tracker.example/p.gif"); } @font-face { font-family: X; src: url(https://t.example/f.woff); }')
            ->call('saveDraft');

        $css = $form->fresh()->settings['custom_css'];
        $this->assertStringNotContainsString('tracker.example', $css);
        $this->assertStringNotContainsString('t.example', $css);
    }
}
