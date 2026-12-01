<?php

namespace App\Console\Commands;

use App\Models\Form;
use App\Support\Retention;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/** EA-3 (D-02/D-05): applies every form's retention period and device-data reduction. */
class ApplyRetention extends Command
{
    protected $signature = 'forms:apply-retention';

    protected $description = 'Delete copies past each form\'s retention period and reduce old device details';

    public function handle(): int
    {
        $deleted = 0;
        $minimised = 0;

        Form::withoutTeamScope()->orderBy('id')->chunkById(100, function ($forms) use (&$deleted, &$minimised): void {
            /** @var Collection<int, Form> $forms */
            foreach ($forms as $form) {
                $result = Retention::apply($form, throttled: false);
                $deleted += $result['deleted'];
                $minimised += $result['minimised'];
            }
        });

        $this->info("Retention applied: {$deleted} copies deleted, {$minimised} copies' device details reduced.");

        return self::SUCCESS;
    }
}
