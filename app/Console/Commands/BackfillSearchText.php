<?php

namespace App\Console\Commands;

use App\Support\AnswerSearch;
use Illuminate\Console\Command;

/**
 * EA-6 (F-06): fills the searchable answer text for copies written before it existed.
 * The migration already runs this; the command is for a re-run. One short write per copy,
 * so it is safe beside live traffic on SQLite.
 */
class BackfillSearchText extends Command
{
    protected $signature = 'forms:backfill-search-text {--chunk=200 : copies read per batch}';

    protected $description = 'Fill the searchable answer text for copies that have none';

    public function handle(): int
    {
        $filled = AnswerSearch::backfill(max(1, (int) $this->option('chunk')));
        $this->info("Searchable text filled for {$filled} copies.");

        return self::SUCCESS;
    }
}
