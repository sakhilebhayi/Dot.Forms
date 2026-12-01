<?php

namespace App\Console\Commands;

use App\Models\FormExport;
use Illuminate\Console\Command;

/** EA-6 (P-02): an export holds personal data, so it is deleted when its time is up. */
class PruneExports extends Command
{
    protected $signature = 'forms:prune-exports';

    protected $description = 'Delete expired export files and their records';

    public function handle(): int
    {
        $this->info('Pruned '.FormExport::prune().' expired exports.');

        return self::SUCCESS;
    }
}
