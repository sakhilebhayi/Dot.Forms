<?php

namespace Tests\Feature;

use App\Models\Form;
use App\Models\FormSubmission;
use App\Models\Team;
use App\Models\User;
use App\Support\EssentialCron;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Digital office O5: each company linked to InfoDot gets one complete report of what was sent in through its forms and not dealt with,
 * as counts per form (answers hold personal data and never leave Dot.Forms), with its card figures.
 */
class ReportActivityToInfoDotTest extends TestCase
{
    use RefreshDatabase;

    private const HUB = 'https://hub.test';

    private const COMPANY = '66666666-6666-4666-8666-666666666666';

    private const LINDI = '77777777-7777-4777-8777-777777777777';

    /** @var list<array<string, mixed>> */
    private array $reports = [];

    private bool $hubDown = false;

    private User $owner;

    private Team $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'forms', 'dotconnect.hub' => self::HUB, 'dotconnect.secret' => Str::random(40)]);

        Http::fake([self::HUB.'/api/connect/v1/activity' => function (Request $request) {
            if ($this->hubDown) {
                return Http::response(null, 500);
            }
            $this->reports[] = $request->data();

            return Http::response(['saved' => count($request['items'])]);
        }]);

        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->company = $this->owner->currentTeam;
        $this->company->forceFill(['personal_team' => false, 'infodot_team_uuid' => self::COMPANY])->save();
    }

    private function form(Team $team, string $title, bool $live = true): Form
    {
        return Form::query()->create([
            'team_id' => $team->id, 'user_id' => $team->user_id, 'title' => $title, 'slug' => Str::slug($title).'-'.Str::random(5),
            'settings' => [], 'is_published' => $live,
        ]);
    }

    private function sent(Form $form, string $at, string $status = 'new', ?User $to = null): FormSubmission
    {
        return FormSubmission::query()->create([
            'form_id' => $form->id, 'data' => ['name' => 'Private Person', 'id_number' => '8001015009087'],
            'submitted_at' => $at, 'status' => $status, 'assigned_to' => $to?->id,
        ]);
    }

    public function test_new_and_assigned_submissions_are_counted_per_form_and_no_answer_leaves_forms(): void
    {
        $lindi = User::factory()->create(['infodot_user_uuid' => self::LINDI]);
        $this->company->users()->attach($lindi, ['role' => 'editor']);
        $sam = User::factory()->create();
        $this->company->users()->attach($sam, ['role' => 'editor']);

        $jobs = $this->form($this->company, 'Job applications');
        $this->sent($jobs, '2026-12-08 09:00:00');
        $this->sent($jobs, '2026-12-10 09:00:00');
        $this->sent($jobs, '2026-12-01 09:00:00', 'closed');
        $this->sent($jobs, '2026-12-09 09:00:00', 'in_review', $lindi);
        $this->sent($jobs, '2026-12-09 12:00:00', 'in_review', $sam);
        $this->sent($jobs, '2026-12-02 09:00:00', 'actioned', $lindi);

        $feedback = $this->form($this->company, 'Customer feedback', false);
        $this->sent($feedback, '2026-12-11 08:00:00');

        $other = User::factory()->withPersonalTeam()->create();
        $this->sent($this->form($other->currentTeam, 'Someone else'), '2026-12-10 09:00:00');

        $this->artisan('forms:report-activity')->assertSuccessful();

        $this->assertCount(1, $this->reports);
        $report = $this->reports[0];
        $this->assertSame([self::COMPANY, true], [$report['company'], $report['complete']]);

        $items = collect($report['items'])->keyBy('id');
        $this->assertEqualsCanonicalizing(
            ['new-'.$jobs->id, 'new-'.$feedback->id, 'assigned-'.$jobs->id.'-'.$lindi->id],
            $items->keys()->all(),
            'Not the closed or actioned ones, not Sam (who did not sign in through InfoDot) as a person, nothing from another company',
        );

        $this->assertSame(['2 new submissions: Job applications', 'Oldest from 8 Dec', 'review', 'approvers'],
            [$items['new-'.$jobs->id]['title'], $items['new-'.$jobs->id]['what'], $items['new-'.$jobs->id]['kind'], $items['new-'.$jobs->id]['audience']]);
        $this->assertSame('1 new submission: Customer feedback', $items['new-'.$feedback->id]['title']);
        $mine = $items['assigned-'.$jobs->id.'-'.$lindi->id];
        $this->assertSame(['1 submission assigned to you: Job applications', 'person', self::LINDI, 'high'], [$mine['title'], $mine['audience'], $mine['person'], $mine['priority']]);
        $this->assertStringContainsString('/forms/'.$jobs->id.'/submissions', $mine['url']);
        $this->assertSame('assigned-'.$jobs->id.'-'.$lindi->id, $report['items'][0]['id'], 'What is assigned to someone comes first');

        $wire = json_encode($report);
        $this->assertStringNotContainsString('Private Person', $wire, 'No answer leaves Dot.Forms');
        $this->assertStringNotContainsString('8001015009087', $wire, 'No answer leaves Dot.Forms');

        $figures = collect($report['summary'])->keyBy('label');
        $this->assertSame([3, 2, 5, 1], [$figures['New submissions']['count'], $figures['In review']['count'], $figures['Sent in this week']['count'], $figures['Live forms']['count']]);
    }

    public function test_a_company_with_nothing_waiting_still_reports_and_others_are_left_out(): void
    {
        $this->company->forceFill(['infodot_team_uuid' => null])->save();
        $this->artisan('forms:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports, 'A company not linked to InfoDot is not reported');

        $this->company->forceFill(['infodot_team_uuid' => self::COMPANY, 'personal_team' => true])->save();
        $this->artisan('forms:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports, 'A personal workspace is not a company');

        $this->company->forceFill(['personal_team' => false])->save();
        $this->artisan('forms:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports[0]['items']);
        $this->assertSame([0, 0, 0, 0], collect($this->reports[0]['summary'])->pluck('count')->all());
    }

    public function test_nothing_is_sent_while_connect_is_off_and_an_unreachable_hub_does_not_fail_the_run(): void
    {
        config(['dotconnect.enabled' => false]);
        $this->artisan('forms:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports);

        config(['dotconnect.enabled' => true]);
        $this->hubDown = true;
        $this->artisan('forms:report-activity')->expectsOutputToContain('1 not reached')->assertSuccessful();
    }

    public function test_the_report_runs_hourly_and_keeps_running_under_essential_only_cron(): void
    {
        config(['dot_cron.essential_only' => true]);
        $schedule = app(Schedule::class);
        EssentialCron::apply($schedule);

        $event = collect($schedule->events())->first(fn ($e) => str_contains((string) $e->command, 'forms:report-activity'));
        $this->assertNotNull($event, 'forms:report-activity is scheduled');
        $this->assertSame('19 * * * *', $event->expression);
        $this->assertTrue($event->filtersPass($this->app), 'It keeps running under essential-only');
    }
}
