<?php

namespace App\Console\Commands;

use App\Models\Form;
use App\Models\FormApprovalStep;
use App\Models\FormSubmission;
use App\Models\Team;
use App\Models\User;
use App\Services\ApprovalChainRunner;
use Carbon\CarbonImmutable;
use Dot\Connect\Hub\Hub;
use Dot\Connect\Support\Connect;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Digital office, O5: tells InfoDot, for each company linked to it, what people sent in through its forms and nobody has dealt with yet,
 * and the figures for its Dot.Forms card. Answers hold personal data, so nothing a person answered ever leaves Dot.Forms: an item is a
 * count for one form ("3 new submissions: Job applications"), and a link to that form's response desk, where the right people read them.
 *
 * New submissions go to the company's owners and admins, per form. Submissions assigned to one of the company's people who signed in
 * through InfoDot go to that person, per form. Each report is the company's whole current set ("complete"), so anything dealt with
 * drops out on the next run. Nothing runs while Dot Connect is off.
 */
class ReportActivityToInfoDot extends Command
{
    protected $signature = 'forms:report-activity';

    protected $description = 'Send each linked company\'s new and assigned form submissions (counts only) to its InfoDot office.';

    /** InfoDot takes at most this many items in one report. */
    private const LIMIT = 100;

    /** Statuses still waiting for someone. */
    private const OPEN = ['new', 'in_review'];

    public function handle(Hub $hub): int
    {
        if (! Connect::enabled()) {
            $this->info('Dot Connect is off; nothing sent.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;

        Team::query()->whereNotNull('infodot_team_uuid')->where('personal_team', false)->orderBy('id')
            ->each(function (Team $team) use ($hub, &$sent, &$failed) {
                try {
                    $response = $hub->request()->post('/activity', [
                        'company' => $team->infodot_team_uuid,
                        'items' => $this->items($team),
                        'complete' => true,
                        'summary' => $this->summary($team),
                    ]);
                } catch (\Throwable $e) {
                    report($e);
                    $failed++;

                    return;
                }

                // 404: the company no longer holds Dot.Forms on InfoDot, or does not exist there. Nothing to tell it.
                $response->successful() || $response->status() === 404 ? $sent++ : $failed++;
            });

        $this->info("Reported for {$sent} companies, {$failed} not reached.");

        return self::SUCCESS;
    }

    /**
     * The company's figures for its Dot.Forms card. A figure with nothing in it is still sent, so the card can say none.
     *
     * @return list<array{label: string, count: int, tone: string, url: string}>
     */
    private function summary(Team $team): array
    {
        $new = $this->submissions($team)->where('status', 'new')->count();
        $review = $this->submissions($team)->where('status', 'in_review')->count();
        $week = $this->submissions($team)->where(fn (Builder $q) => $q->where('submitted_at', '>=', now()->subDays(7))
            ->orWhere(fn (Builder $w) => $w->whereNull('submitted_at')->where('created_at', '>=', now()->subDays(7))))->count();
        // Approval chains A3: a fifth figure, only for a company that uses a chain on any form, so other cards stay as they were.
        $chains = FormApprovalStep::query()->whereIn('form_id', Form::query()->where('team_id', $team->id)->select('id'))->exists();
        $approval = $chains ? $this->submissions($team)->whereNull('decision')->whereHas('approvals')->count() : null;
        $live = Form::query()->where('team_id', $team->id)->where('is_published', true)->whereNull('archived_at')->count();
        $url = route('dashboard');

        $figures = [
            ['label' => 'New submissions', 'count' => $new, 'tone' => $new > 0 ? 'attention' : 'normal', 'url' => $url],
            ['label' => 'In review', 'count' => $review, 'tone' => $review > 0 ? 'warning' : 'normal', 'url' => $url],
            ['label' => 'Sent in this week', 'count' => $week, 'tone' => $week > 0 ? 'good' : 'normal', 'url' => $url],
            ['label' => 'Live forms', 'count' => $live, 'tone' => 'normal', 'url' => $url],
        ];

        if ($approval !== null) {
            $figures[] = ['label' => 'Waiting for approval', 'count' => $approval, 'tone' => $approval > 0 ? 'warning' : 'normal', 'url' => $url];
        }

        return $figures;
    }

    /** @return list<array<string, string>> */
    private function items(Team $team): array
    {
        $forms = Form::query()->where('team_id', $team->id)->get()->keyBy('id');
        $people = $team->allUsers()->whereNotNull('infodot_user_uuid')->keyBy('id');

        $new = $this->submissions($team)->where('status', 'new')
            ->selectRaw('form_id, count(*) as waiting, min(coalesce(submitted_at, created_at)) as oldest')
            ->groupBy('form_id')->get()
            ->map(function (FormSubmission $row) use ($forms, $team) {
                $form = $forms->get($row->form_id);
                $n = (int) $row->getAttribute('waiting');
                $oldest = CarbonImmutable::parse((string) $row->getAttribute('oldest'));

                return $this->item('new-'.$form->id, $n.' new '.str('submission')->plural($n).': '.$form->title, 'Oldest from '.$oldest->format('j M'),
                    'review', $this->desk($team, $form), $oldest, 'normal', null);
            });

        $assigned = $this->submissions($team)->whereIn('status', self::OPEN)->whereIn('assigned_to', $people->keys())
            ->selectRaw('form_id, assigned_to, count(*) as waiting, min(coalesce(submitted_at, created_at)) as oldest')
            ->groupBy('form_id', 'assigned_to')->get()
            ->map(function (FormSubmission $row) use ($forms, $people, $team) {
                $form = $forms->get($row->form_id);
                $n = (int) $row->getAttribute('waiting');
                $oldest = CarbonImmutable::parse((string) $row->getAttribute('oldest'));

                return $this->item('assigned-'.$form->id.'-'.$row->assigned_to, $n.' '.str('submission')->plural($n).' assigned to you: '.$form->title,
                    'Oldest from '.$oldest->format('j M'), 'review', $this->desk($team, $form), $oldest, 'high', $people->get((int) $row->assigned_to));
            });

        // Approval chains A3: one item per person with copies at their step, per form ("2 copies wait for your approval").
        $runner = app(ApprovalChainRunner::class);
        $awaiting = [];
        foreach ($people as $person) {
            $rows = $runner->scopeWaitingFor($this->submissions($team), $person)
                ->selectRaw('form_id, count(*) as waiting, min(coalesce(submitted_at, created_at)) as oldest')
                ->groupBy('form_id')->get();
            foreach ($rows as $row) {
                $form = $forms->get($row->form_id);
                $n = (int) $row->getAttribute('waiting');
                $oldest = CarbonImmutable::parse((string) $row->getAttribute('oldest'));
                $awaiting[] = $this->item('approval-'.$form->id.'-'.$person->id, $n.' '.str('copy')->plural($n).' '.($n === 1 ? 'waits' : 'wait').' for your approval: '.$form->title,
                    'Oldest from '.$oldest->format('j M'), 'review', route('teams.forms.submissions', [$team, $form, 'show' => 'mine']), $oldest, 'high', $person);
            }
        }

        return $new->concat($assigned)->concat($awaiting)->sortBy([['priority', 'asc'], ['at', 'asc']])->take(self::LIMIT)
            ->map(fn (array $item) => array_filter($item, fn ($v) => $v !== null))->values()->all();
    }

    /** @return Builder<FormSubmission> */
    private function submissions(Team $team): Builder
    {
        return FormSubmission::query()->whereIn('form_id', Form::query()->where('team_id', $team->id)->select('id'));
    }

    private function desk(Team $team, Form $form): string
    {
        return route('teams.forms.submissions', [$team, $form]);
    }

    /** @return array<string, string|null> */
    private function item(string $id, string $title, string $what, string $kind, string $url, CarbonImmutable $at, string $priority, ?User $user): array
    {
        $person = $user?->infodot_user_uuid;

        return [
            'id' => $id,
            'title' => mb_substr($title, 0, 160),
            'what' => $what,
            'kind' => $kind,
            'url' => $url,
            'at' => $at->toIso8601String(),
            'priority' => $priority,
            'audience' => $person !== null ? 'person' : 'approvers',
            'person' => $person,
        ];
    }
}
