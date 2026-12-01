<?php

namespace Tests\Feature;

use App\Console\Commands\PruneExports;
use App\Jobs\AnalyzeFormSubmissionsJob;
use App\Jobs\BuildSubmissionsExportJob;
use App\Jobs\GenerateAiFormBlueprintJob;
use App\Livewire\Dashboard\Analytics;
use App\Livewire\Forms\AiAnalytics;
use App\Livewire\Forms\AiBuilder;
use App\Livewire\Forms\Submissions;
use App\Models\Form;
use App\Models\FormExport;
use App\Models\FormSubmission;
use App\Models\User;
use App\Services\Ai\AiFormGenerator;
use App\Support\AiResults;
use App\Support\AnswerSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-6: indexes, the analytics N+1, queued exports, searchable text, the ai queue. */
class Ea6PerformanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function form(User $owner, string $title = 'Intake'): Form
    {
        $form = Form::query()->create([
            'team_id' => $owner->currentTeam->id, 'user_id' => $owner->id,
            'title' => $title, 'slug' => 'f-'.uniqid(), 'settings' => [], 'is_published' => true,
        ]);
        $form->fields()->create(['type' => 'text', 'label' => 'Name', 'options' => ['field_key' => 'n'], 'validation_rules' => [], 'order' => 1]);

        return $form->fresh('fields');
    }

    private function copy(Form $form, string $answer): FormSubmission
    {
        return FormSubmission::query()->create([
            'form_id' => $form->id, 'submitted_at' => now(), 'completion_seconds' => 20,
            'data' => [$form->fields->first()->id => $answer],
        ]);
    }

    private function member(User $owner, string $role): User
    {
        $user = User::factory()->create();
        $owner->currentTeam->users()->attach($user, ['role' => $role]);
        $user->forceFill(['current_team_id' => $owner->currentTeam->id])->save();

        return $user;
    }

    private function queries(callable $run): int
    {
        $count = 0;
        DB::listen(function () use (&$count): void {
            $count++;
        });
        $run();

        return $count;
    }

    // P-04 ---------------------------------------------------------------------------

    public function test_the_hot_lookups_have_indexes(): void
    {
        foreach ([
            ['form_fields', 'form_fields_form_id_order_index'],
            ['forms', 'forms_team_id_index'],
            ['forms', 'forms_user_id_index'],
            ['form_submissions', 'form_submissions_submitted_at_index'],
            ['form_submissions', 'form_submissions_assigned_to_index'],
            ['form_submissions', 'form_submissions_user_id_index'],
        ] as [$table, $index]) {
            $this->assertTrue(Schema::hasIndex($table, $index), "$table.$index");
        }
    }

    // P-01 ---------------------------------------------------------------------------

    public function test_the_analytics_dashboard_runs_a_fixed_number_of_queries(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $counts = [];

        foreach ([2, 20] as $forms) {
            Form::query()->whereNotNull('id')->get()->each->delete();
            for ($i = 0; $i < $forms; $i++) {
                $form = $this->form($user, "Form $i");
                $this->copy($form, 'a');
                $this->copy($form, 'b');
            }
            $this->actingAs($user);
            $counts[$forms] = $this->queries(fn () => Livewire::test(Analytics::class)->assertOk());
        }

        $this->assertSame($counts[2], $counts[20], 'query count must not grow with the number of forms');
        $this->assertLessThan(30, $counts[20]);
    }

    public function test_the_analytics_figures_are_unchanged(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $a = $this->form($user, 'A');
        $b = $this->form($user, 'B');
        $this->copy($a, 'x');
        $this->copy($a, 'y');
        $this->copy($b, 'z');
        FormSubmission::query()->create(['form_id' => $b->id, 'submitted_at' => now()->subDays(3), 'completion_seconds' => 40, 'data' => []]);

        $this->actingAs($user);
        $page = Livewire::test(Analytics::class);

        $this->assertSame(4, $page->get('stats')['total_submissions']);
        $this->assertSame(25, $page->get('stats')['avg_completion_seconds']);
        $this->assertSame([0, 0, 0, 1, 0, 0, 3], $page->get('submissionData'));
    }

    // F-06 ---------------------------------------------------------------------------

    public function test_the_search_text_follows_the_answers_on_every_write(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $form = $this->form($user);
        $copy = $this->copy($form, '  Thandi   NKOSI ');

        $this->assertSame('thandi nkosi', $copy->fresh()->search_text);

        $copy->update(['data' => [$form->fields->first()->id => 'Zoë Müller']]);
        $this->assertSame('zoë müller', $copy->fresh()->search_text);

        $copy->update(['status' => 'closed']);
        $this->assertSame('zoë müller', $copy->fresh()->search_text);
    }

    public function test_the_search_finds_text_as_typed_and_nothing_else(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $form = $this->form($user);
        $this->copy($form, 'Zoë Müller / Cape Town');
        $this->copy($form, '100% sure');
        $this->copy($form, 'plain');

        $find = fn (string $term) => AnswerSearch::apply(FormSubmission::query(), $term)->count();

        $this->assertSame(1, $find('müller'), 'non-ASCII');
        $this->assertSame(1, $find('zoë müller / cape'), 'a slash');
        $this->assertSame(1, $find('100%'), 'a literal percent');
        $this->assertSame(0, $find('%'.'xyz'), 'wildcards do not match everything');
        $this->assertSame(0, $find('_lain'), 'underscore is literal');
        $this->assertSame(1, $find('plain'));
        $this->assertSame(0, $find('{"'.$form->fields->first()->id), 'JSON keys are not text');
    }

    public function test_a_copy_without_search_text_is_still_found_until_the_backfill_runs(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $form = $this->form($user);
        $copy = $this->copy($form, 'Legacy Answer');
        DB::table('form_submissions')->where('id', $copy->id)->update(['search_text' => null]);

        $this->assertSame(1, AnswerSearch::apply(FormSubmission::query(), 'legacy')->count());

        $this->artisan('forms:backfill-search-text')->assertSuccessful();

        $this->assertSame('legacy answer', $copy->fresh()->search_text);
        $this->assertSame(1, AnswerSearch::apply(FormSubmission::query(), 'legacy')->count());
    }

    public function test_the_desk_search_uses_the_text_column(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $form = $this->form($user);
        $this->copy($form, 'Sipho');
        $this->copy($form, 'Naledi');
        $this->actingAs($user);

        Livewire::test(Submissions::class, ['team' => $user->currentTeam, 'form' => $form])
            ->set('search', 'naledi')
            ->assertSee('Naledi')
            ->assertDontSee('Sipho');
    }

    // P-02 ---------------------------------------------------------------------------

    private function requestExport(User $owner, Form $form, string $format = 'csv')
    {
        $this->actingAs($owner);

        return Livewire::test(Submissions::class, ['team' => $owner->currentTeam, 'form' => $form])
            ->set('selectedFieldIds', $form->fields->pluck('id')->all())
            ->call($format === 'csv' ? 'exportCsv' : 'exportExcel');
    }

    public function test_an_export_is_queued_built_and_downloaded_from_a_signed_link(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $this->copy($form, '=HYPERLINK("http://x.test")');
        $this->copy($form, 'Thandi');

        Queue::fake();
        $this->requestExport($owner, $form)->assertOk();
        Queue::assertPushed(BuildSubmissionsExportJob::class);

        $export = FormExport::query()->firstOrFail();
        $this->assertSame('pending', $export->status);

        (new BuildSubmissionsExportJob($export->id))->handle();
        $export->refresh();
        $this->assertTrue($export->isReady());
        $this->assertSame(2, $export->row_count);

        $url = URL::temporarySignedRoute('teams.forms.exports.download', now()->addMinutes(5), ['team' => $owner->currentTeam->id, 'form' => $form->id, 'export' => $export->id]);
        $body = $this->actingAs($owner)->get($url)->assertOk()->streamedContent();

        $this->assertStringContainsString('Thandi', $body);
        $this->assertStringContainsString("'=HYPERLINK", $body, 'formula injection is still neutralised');
        $this->assertStringNotContainsString(',=HYPERLINK', $body);
        $this->assertDatabaseHas('form_audit_events', ['action' => 'copies.export_downloaded']);
    }

    public function test_an_xlsx_export_is_built(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $this->copy($form, 'Thandi');

        Queue::fake();
        $this->requestExport($owner, $form, 'xlsx');
        $export = FormExport::query()->firstOrFail();
        (new BuildSubmissionsExportJob($export->id))->handle();

        $this->assertTrue($export->fresh()->isReady());
        Storage::disk('local')->assertExists($export->fresh()->path);
        $this->assertStringStartsWith('PK', Storage::disk('local')->get($export->fresh()->path));
    }

    public function test_a_very_large_form_is_exported_as_csv_not_xlsx(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $this->copy($form, 'a');
        $this->copy($form, 'b');
        config(['dotforms.exports.xlsx_max_rows' => 1]);

        Queue::fake();
        $this->requestExport($owner, $form, 'xlsx');

        $this->assertSame('csv', FormExport::query()->firstOrFail()->format);
    }

    public function test_submits_from_several_processes_at_once_all_land_even_during_an_export(): void
    {
        if (! function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is disabled.');
        }

        $out = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('bin/ea6-measure.php')).' run --copies=300 --workers=4 --submits=10 --label=test 2>/dev/null');
        $report = json_decode((string) $out, true);

        $this->assertIsArray($report, 'the measurement script produced a report');
        foreach (['concurrent_submit', 'concurrent_submit_during_export'] as $run) {
            $this->assertSame(40, $report[$run]['submits_ok'], "$run: every submit landed: ".json_encode($report[$run]['errors'] ?? []));
            $this->assertSame(0, $report[$run]['failed'], "$run: no 'database is locked'");
        }
        $this->assertSame('queued job', $report['concurrent_submit_during_export']['export']['mode']);
        $this->assertLessThan(5000, $report['concurrent_submit_during_export']['max_ms'], 'no submit waited out the busy timeout');
    }

    public function test_only_the_person_who_asked_may_download_and_the_link_must_be_signed_and_live(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $this->copy($form, 'Thandi');
        $editor = $this->member($owner, 'editor');

        Queue::fake();
        $this->requestExport($owner, $form);
        $export = FormExport::query()->firstOrFail();
        (new BuildSubmissionsExportJob($export->id))->handle();
        $args = ['team' => $owner->currentTeam->id, 'form' => $form->id, 'export' => $export->id];

        $signed = URL::temporarySignedRoute('teams.forms.exports.download', now()->addMinutes(5), $args);
        $this->actingAs($editor)->get($signed)->assertNotFound();
        $this->actingAs($owner)->get(route('teams.forms.exports.download', $args))->assertForbidden();
        $this->actingAs($owner)->get(URL::temporarySignedRoute('teams.forms.exports.download', now()->subMinute(), $args))->assertForbidden();

        $export->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->actingAs($owner)->get($signed)->assertStatus(410);
    }

    public function test_a_member_who_may_no_longer_read_copies_cannot_download(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $editor = $this->member($owner, 'editor');

        Queue::fake();
        $this->requestExport($editor, $form);
        $export = FormExport::query()->firstOrFail();
        (new BuildSubmissionsExportJob($export->id))->handle();

        $owner->currentTeam->users()->detach($editor);
        $editor->forceFill(['current_team_id' => null])->save();

        $url = URL::temporarySignedRoute('teams.forms.exports.download', now()->addMinutes(5), ['team' => $owner->currentTeam->id, 'form' => $form->id, 'export' => $export->id]);
        $this->actingAs($editor->fresh())->get($url)->assertForbidden();
    }

    public function test_requesting_an_export_still_needs_the_view_permission_and_is_capped(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $stranger = User::factory()->withPersonalTeam()->create();

        Queue::fake();
        $this->actingAs($stranger);
        Livewire::test(Submissions::class, ['team' => $owner->currentTeam, 'form' => $form])->assertForbidden();

        for ($i = 0; $i < 5; $i++) {
            $this->requestExport($owner, $form);
        }
        $this->assertSame(FormExport::MAX_PENDING, FormExport::query()->count());
    }

    public function test_the_export_reads_in_chunks_and_holds_no_write_transaction(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        foreach (range(1, 7) as $i) {
            $this->copy($form, "row $i");
        }
        config(['dotforms.exports.chunk' => 3]);

        Queue::fake();
        $this->requestExport($owner, $form);
        $export = FormExport::query()->firstOrFail();

        $reads = 0;
        $inTransaction = false;
        DB::listen(function ($query) use (&$reads, &$inTransaction): void {
            if (str_contains($query->sql, 'form_submissions') && str_starts_with($query->sql, 'select')) {
                $reads++;
            }
            $inTransaction = $inTransaction || DB::transactionLevel() > 1;
        });
        (new BuildSubmissionsExportJob($export->id))->handle();

        $this->assertGreaterThanOrEqual(3, $reads, 'read in chunks of 3');
        $this->assertFalse($inTransaction);
        $lines = array_filter(explode("\n", Storage::disk('local')->get($export->fresh()->path)));
        $this->assertCount(8, $lines);
        $this->assertStringContainsString('row 7', $lines[1], 'newest first');
    }

    public function test_expired_exports_are_pruned_with_their_files(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        Queue::fake();
        $this->requestExport($owner, $form);
        $export = FormExport::query()->firstOrFail();
        (new BuildSubmissionsExportJob($export->id))->handle();
        $path = $export->fresh()->path;
        $export->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->artisan(PruneExports::class)->assertSuccessful();

        $this->assertSame(0, FormExport::query()->count());
        Storage::disk('local')->assertMissing($path);
    }

    // P-06 ---------------------------------------------------------------------------

    public function test_ai_work_goes_on_the_ai_queue_and_comes_back_through_a_poll(): void
    {
        config(['services.openai.key' => 'sk-test']);
        $owner = User::factory()->withPersonalTeam()->create();
        $this->actingAs($owner);
        Queue::fake();

        $page = Livewire::test(AiBuilder::class, ['team' => $owner->currentTeam])
            ->set('prompt', 'A leave application form with dates')
            ->call('generate')
            ->assertHasNoErrors();

        Queue::assertPushedOn('ai', GenerateAiFormBlueprintJob::class);
        $this->assertNotNull($page->get('awaiting'));

        Queue::fake(); // now run the job for real
        $job = new GenerateAiFormBlueprintJob('A leave application form with dates', $page->get('awaiting'));
        config(['services.openai.key' => '']);
        $job->handle(app(AiFormGenerator::class));

        $page->call('checkGeneration');
        $this->assertTrue($page->get('generated'));
        $this->assertNull($page->get('awaiting'));
    }

    public function test_without_a_provider_key_the_draft_is_instant_and_inline(): void
    {
        config(['services.openai.key' => '']);
        $owner = User::factory()->withPersonalTeam()->create();
        $this->actingAs($owner);

        $page = Livewire::test(AiBuilder::class, ['team' => $owner->currentTeam])
            ->set('prompt', 'A leave application form with dates')
            ->call('generate')
            ->assertHasNoErrors();

        $this->assertTrue($page->get('generated'));
        $this->assertNull($page->get('awaiting'));
        $this->assertNotSame([], $page->get('fields'), 'the inline draft carries real fields');
    }

    public function test_a_queued_ai_result_is_not_readable_by_another_user(): void
    {
        $token = AiResults::open(1);
        AiResults::finish($token, ['title' => 'x']);

        $this->assertNotNull(AiResults::read($token, 1));
        $this->assertNull(AiResults::read($token, 2));
        $this->assertNull(AiResults::read('nope', 1));
    }

    public function test_the_analysis_job_is_on_the_ai_queue(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);

        $this->assertSame('ai', (new AnalyzeFormSubmissionsJob($form))->queue);
        $this->assertSame('ai', (new GenerateAiFormBlueprintJob('x'))->queue);
    }

    public function test_the_inline_summary_stores_a_real_analysis(): void
    {
        config(['services.openai.key' => '']);
        $owner = User::factory()->withPersonalTeam()->create();
        $form = $this->form($owner);
        $this->copy($form, 'Great service, thank you');
        $this->actingAs($owner);

        $page = Livewire::test(AiAnalytics::class, ['team' => $owner->currentTeam, 'form' => $form])
            ->call('summarize');

        $this->assertNotNull($page->get('analysis')['summary']);
        $this->assertDatabaseCount('ai_suggestions', 1);
    }
}
