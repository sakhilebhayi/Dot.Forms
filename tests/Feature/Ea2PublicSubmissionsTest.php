<?php

namespace Tests\Feature;

use App\Livewire\Forms\Builder;
use App\Livewire\Forms\PublicView;
use App\Models\Form;
use App\Models\FormField;
use App\Models\FormSubmission;
use App\Models\User;
use App\Support\RespondentFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-2: public submissions and respondents' files. */
class Ea2PublicSubmissionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        Storage::fake('public');
    }

    /** @return array{0: User, 1: Form, 2: FormField} */
    private function form(array $settings = [], string $type = 'text'): array
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = Form::query()->create([
            'team_id' => $owner->currentTeam->id, 'user_id' => $owner->id,
            'title' => 'Intake', 'slug' => 'intake-'.uniqid(), 'settings' => $settings, 'is_published' => true,
        ]);
        $field = $form->fields()->create([
            'type' => $type, 'label' => 'Answer', 'options' => ['field_key' => 'a'], 'validation_rules' => [], 'order' => 1,
        ]);

        return [$owner, $form, $field];
    }

    // F-02 / F-03 ---------------------------------------------------------------------

    public function test_a_closed_form_takes_no_answers_even_without_the_scheduled_job(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00'); // UTC = 11:00 in South Africa
        [, $form, $field] = $this->form(['close_at' => '2026-12-01T10:30']); // 10:30 SA time, already past

        Livewire::test(PublicView::class, ['slug' => $form->slug])
            ->assertSee('CLOSED')
            ->set('answers.'.$field->id, 'late')
            ->call('submit')
            ->assertHasErrors('website');

        $this->assertSame(0, FormSubmission::query()->count());
    }

    public function test_open_dates_are_read_in_south_african_time(): void
    {
        Carbon::setTestNow('2026-12-01 07:30:00'); // 09:30 in South Africa
        [, $form, $field] = $this->form(['open_at' => '2026-12-01T10:00']);

        Livewire::test(PublicView::class, ['slug' => $form->slug])
            ->assertSee('NOT YET OPEN')
            ->set('answers.'.$field->id, 'early')
            ->call('submit')
            ->assertHasErrors('website');

        Carbon::setTestNow('2026-12-01 08:01:00'); // 10:01 in South Africa
        Livewire::test(PublicView::class, ['slug' => $form->slug])
            ->set('answers.'.$field->id, 'on time')
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertSame(1, FormSubmission::query()->count());
    }

    public function test_the_response_limit_holds(): void
    {
        [, $form, $field] = $this->form(['limit_responses' => 1]);

        $first = Livewire::test(PublicView::class, ['slug' => $form->slug]);
        $second = Livewire::test(PublicView::class, ['slug' => $form->slug]);

        $first->set('answers.'.$field->id, 'one')->call('submit')->assertHasNoErrors()->assertSee('RECEIVED');
        $second->set('answers.'.$field->id, 'two')->call('submit')->assertHasErrors('website');

        $this->assertSame(1, FormSubmission::query()->count());
    }

    public function test_a_page_opened_before_unpublishing_cannot_submit(): void
    {
        [, $form, $field] = $this->form();
        $page = Livewire::test(PublicView::class, ['slug' => $form->slug]);

        $form->update(['is_published' => false]);

        $page->set('answers.'.$field->id, 'stale tab')->call('submit')->assertHasErrors('website');
        $this->assertSame(0, FormSubmission::query()->count());
    }

    // S-16 / S-20 / S-24 --------------------------------------------------------------

    public function test_only_the_forms_own_fields_are_stored(): void
    {
        [, $form, $field] = $this->form();

        Livewire::test(PublicView::class, ['slug' => $form->slug])
            ->set('answers.'.$field->id, 'real')
            ->set('answers.999999', str_repeat('x', 5000))
            ->set('answers.evil', ['nested' => ['deep' => 'value']])
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertSame([$field->id => 'real'], FormSubmission::query()->firstOrFail()->data);
    }

    public function test_timing_token_and_preview_state_cannot_be_set_by_the_client(): void
    {
        [, $form] = $this->form();

        foreach (['startedAt' => 0, 'clientToken' => 'aaaaaaaaaaaaaaaaaaaaaaaa', 'isPreview' => true] as $property => $value) {
            try {
                Livewire::test(PublicView::class, ['slug' => $form->slug])->set($property, $value);
                $this->fail("{$property} should be locked");
            } catch (CannotUpdateLockedPropertyException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_timing_check_uses_the_servers_start_time(): void
    {
        config()->set('dotforms.forms.min_submit_seconds', 2);
        [, $form, $field] = $this->form();

        $page = Livewire::test(PublicView::class, ['slug' => $form->slug])->set('answers.'.$field->id, 'quick');
        $page->call('submit')->assertHasErrors('website');

        $this->travel(3)->seconds();
        $page->call('submit')->assertHasNoErrors();
    }

    public function test_failed_attempts_and_the_per_form_ceiling_are_limited(): void
    {
        [, $form, $field] = $this->form();
        $field->update(['validation_rules' => ['required']]);

        $page = Livewire::test(PublicView::class, ['slug' => $form->slug]);
        foreach (range(1, 30) as $attempt) {
            $page->call('submit'); // empty required answer: a failed attempt
        }
        $page->set('answers.'.$field->id, 'finally')->call('submit')->assertHasErrors('website');
        $this->assertSame(0, FormSubmission::query()->count());

        config()->set('dotforms.forms.max_copies_per_hour', 2);
        [, $busy, $busyField] = $this->form();
        foreach (range(1, 3) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.'.$i]);
            Livewire::test(PublicView::class, ['slug' => $busy->slug])
                ->set('answers.'.$busyField->id, 'copy '.$i)
                ->call('submit');
        }
        $this->assertSame(2, FormSubmission::query()->where('form_id', $busy->id)->count());
    }

    public function test_the_human_check_is_enforced_when_switched_on(): void
    {
        config()->set('services.turnstile', ['site_key' => 'site', 'secret_key' => 'secret']);
        Http::fake(['challenges.cloudflare.com/*' => Http::sequence()
            ->push(['success' => false])
            ->push(['success' => true])]);
        [, $form, $field] = $this->form();

        $page = Livewire::test(PublicView::class, ['slug' => $form->slug])->set('answers.'.$field->id, 'human?');
        $page->call('submit')->assertHasErrors('challengeToken');
        $page->set('challengeToken', 'token-from-widget')->call('submit')->assertHasErrors('challengeToken');
        $page->call('submit')->assertHasNoErrors();

        $this->assertSame(1, FormSubmission::query()->count());
    }

    public function test_a_nested_trigger_answer_never_breaks_the_page(): void
    {
        [, $form, $trigger] = $this->form();
        $form->fields()->create([
            'type' => 'text', 'label' => 'Follow-up', 'order' => 2, 'validation_rules' => [],
            'options' => ['field_key' => 'b', 'visibility' => ['logic' => 'all', 'rules' => [['trigger_field_key' => 'a', 'operator' => 'equals', 'value' => 'x']]]],
        ]);

        Livewire::test(PublicView::class, ['slug' => $form->slug])
            ->set('answers.'.$trigger->id, ['deep' => ['nested']])
            ->assertOk();
    }

    // S-02 / S-19 / U-03 --------------------------------------------------------------

    public function test_active_content_is_refused_and_good_files_go_to_the_private_disk(): void
    {
        [, $form, $field] = $this->form([], 'file');

        // Livewire's test harness reports the type a fake declares (in production the type
        // is read from the file's bytes -- proven below with the validator on real files).
        foreach ([
            UploadedFile::fake()->createWithContent('cv.pdf', '<html><script>alert(1)</script></html>')->mimeType('text/html'),
            UploadedFile::fake()->createWithContent('logo.png', '<svg xmlns="http://www.w3.org/2000/svg"/>')->mimeType('image/svg+xml'),
        ] as $hostile) {
            Livewire::test(PublicView::class, ['slug' => $form->slug])
                ->set('uploads.'.$field->id, $hostile)
                ->call('submit')
                ->assertHasErrors('uploads.'.$field->id);
        }
        $this->assertSame(0, FormSubmission::query()->count());

        Livewire::test(PublicView::class, ['slug' => $form->slug])
            ->set('uploads.'.$field->id, UploadedFile::fake()->create('cv.pdf', 40, 'application/pdf'))
            ->call('submit')
            ->assertHasNoErrors();

        $path = FormSubmission::query()->firstOrFail()->data[$field->id];
        $this->assertStringStartsWith('respondent-files/'.$form->id.'/', $path);
        Storage::disk('local')->assertExists($path);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_the_allow_list_reads_the_files_bytes_not_its_name(): void
    {
        $rule = ['file', 'mimes:'.implode(',', RespondentFiles::EXTENSIONS)];
        $real = function (string $name, string $bytes): UploadedFile {
            $path = tempnam(sys_get_temp_dir(), 'ea2');
            file_put_contents($path, $bytes);

            return new UploadedFile($path, $name, null, null, true);
        };

        $this->assertTrue(Validator::make(
            ['f' => $real('cv.pdf', '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>')], ['f' => $rule])->fails());
        $this->assertTrue(Validator::make(
            ['f' => $real('logo.png', '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')], ['f' => $rule])->fails());
        $this->assertFalse(Validator::make(
            ['f' => $real('cv.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF")], ['f' => $rule])->fails());
    }

    public function test_files_download_only_for_members_who_may_read_copies(): void
    {
        [$owner, $form, $field] = $this->form([], 'file');
        Storage::disk('local')->put('respondent-files/'.$form->id.'/cv.pdf', '%PDF-1.4 test');
        $copy = FormSubmission::query()->create([
            'form_id' => $form->id, 'submitted_at' => now(), 'data' => [$field->id => 'respondent-files/'.$form->id.'/cv.pdf'],
        ]);
        $url = route('teams.forms.copies.file', ['team' => $owner->currentTeam, 'form' => $form, 'submission' => $copy->id, 'field' => $field->id]);

        $this->get($url)->assertRedirect(); // signed out

        $response = $this->actingAs($owner)->get($url)->assertOk();
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('sandbox', (string) $response->headers->get('Content-Security-Policy'));

        $outsider = User::factory()->withPersonalTeam()->create();
        $this->assertContains($this->actingAs($outsider)->get($url)->status(), [403, 404]);

        // A copy whose stored value points anywhere but this form's own folder is never served.
        $copy->update(['data' => [$field->id => '../../.env']]);
        $this->actingAs($owner)->get($url)->assertNotFound();
    }

    public function test_existing_public_files_move_to_the_private_disk(): void
    {
        [, $form, $field] = $this->form([], 'file');
        Storage::disk('public')->put('forms/'.$form->id.'/old.pdf', '%PDF-1.4 old');
        $copy = FormSubmission::query()->create([
            'form_id' => $form->id, 'submitted_at' => now(), 'data' => [$field->id => 'forms/'.$form->id.'/old.pdf'],
        ]);

        $this->artisan('forms:move-respondent-files')->assertSuccessful();
        Storage::disk('public')->assertExists('forms/'.$form->id.'/old.pdf'); // dry run

        $this->artisan('forms:move-respondent-files', ['--apply' => true])->assertSuccessful();

        $this->assertSame('respondent-files/'.$form->id.'/old.pdf', $copy->fresh()->data[$field->id]);
        Storage::disk('local')->assertExists('respondent-files/'.$form->id.'/old.pdf');
        Storage::disk('public')->assertMissing('forms/'.$form->id.'/old.pdf');
    }

    // S-11 ------------------------------------------------------------------------------

    public function test_the_builder_ignores_a_cover_path_typed_by_the_client(): void
    {
        [$owner, $form] = $this->form(['cover_path' => 'form-covers/real.jpg']);

        $this->actingAs($owner);
        Livewire::test(Builder::class, ['team' => $owner->currentTeam, 'form' => $form])
            ->set('settings.cover_path', 'respondent-files/9/someone-elses.pdf')
            ->call('saveDraft')
            ->assertHasNoErrors();

        $this->assertSame('form-covers/real.jpg', $form->fresh()->settings['cover_path']);
    }
}
