<?php

namespace App\Console\Commands;

use App\Models\Form;
use App\Support\AnswerKeyRepair;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * EA-1 (F-01): re-attach answers detached by the old builder save. A dry run by default:
 * it prints what it would change and writes the full plan to storage/app/repairs/.
 * Take a verified backup before running it with --apply.
 */
class RepairAnswerKeys extends Command
{
    protected $signature = 'forms:repair-answer-keys {--form= : only this form id} {--apply : write the changes (default is a dry run)}';

    protected $description = 'Re-attach answers that older builder saves detached from their fields (dry run unless --apply)';

    public function handle(AnswerKeyRepair $repair): int
    {
        /** @var Collection<int, Form> $forms */
        $forms = Form::withoutTeamScope()
            ->when($this->option('form'), fn ($q, $id) => $q->whereKey((int) $id))
            ->orderBy('id')
            ->get();

        $totals = ['copies' => 0, 'orphaned' => 0, 'mapped' => 0, 'partial' => 0, 'ambiguous' => 0, 'unmatched' => 0];
        $reports = [];
        $rows = [];

        foreach ($forms as $form) {
            $report = $repair->plan($form);
            $reports[] = $report;

            foreach (array_keys($totals) as $k) {
                $totals[$k] += $report[$k];
            }

            if ($report['orphaned'] > 0) {
                $rows[] = [$form->id, $report['copies'], $report['orphaned'], $report['mapped'], $report['partial'], $report['ambiguous'], $report['unmatched']];
            }
        }

        $this->table(['form', 'copies', 'detached', 'mapped', 'partial', 'ambiguous', 'unmatched'], $rows);
        $this->line(sprintf('All forms: %d copies, %d with detached answers: %d fully mapped, %d partly, %d ambiguous (left alone), %d unmatched (field removed).',
            $totals['copies'], $totals['orphaned'], $totals['mapped'], $totals['partial'], $totals['ambiguous'], $totals['unmatched']));

        $path = 'repairs/answer-keys-'.now()->format('Ymd-His').($this->option('apply') ? '-applied' : '-dry-run').'.json';
        Storage::disk('local')->put($path, json_encode($reports, JSON_PRETTY_PRINT));
        $this->line('Plan written to storage/app/'.$path.' (record ids only, no answer text).');

        if (! $this->option('apply')) {
            $this->info('Dry run: nothing changed. Re-run with --apply after a verified backup.');

            return self::SUCCESS;
        }

        $written = DB::transaction(fn () => array_sum(array_map(fn ($r) => $repair->apply($r), $reports)));
        $this->info("Applied: {$written} copies rewritten.");

        return self::SUCCESS;
    }
}
