<?php

namespace App\Console\Commands;

use App\Models\FormSubmission;
use App\Support\RespondentFiles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * EA-2 (S-02/S-19): moves respondents' files and signatures that older releases kept on
 * the public disk onto the private disk, and points each copy at the new place. Runs once
 * from a migration; safe to re-run (moved files are skipped). Dry run unless --apply.
 */
class MoveRespondentFiles extends Command
{
    protected $signature = 'forms:move-respondent-files {--apply : move the files (default is a dry run)}';

    protected $description = 'Move respondent files from the public disk to the private disk';

    public function handle(): int
    {
        $public = Storage::disk((string) config('dotforms.forms.upload_disk', 'public'));
        $private = Storage::disk(RespondentFiles::disk());
        $apply = (bool) $this->option('apply');
        $moved = 0;
        $missing = 0;

        $fileFieldIds = DB::table('form_fields')->whereIn('type', ['file', 'signature'])->pluck('form_id', 'id');

        if ($fileFieldIds->isEmpty()) {
            $this->line('No file or signature fields: nothing to move.');

            return self::SUCCESS;
        }

        FormSubmission::query()->whereIn('form_id', $fileFieldIds->unique()->values())->orderBy('id')
            ->chunkById(200, function ($copies) use ($public, $private, $apply, $fileFieldIds, &$moved, &$missing): void {
                foreach ($copies as $copy) {
                    $data = is_array($copy->data) ? $copy->data : [];
                    $changed = false;

                    foreach ($data as $fieldId => $value) {
                        if ((int) ($fileFieldIds[(int) $fieldId] ?? 0) !== (int) $copy->form_id) {
                            continue;
                        }

                        $legacy = 'forms/'.$copy->form_id.'/';
                        if (! is_string($value) || ! str_starts_with($value, $legacy) || str_contains($value, '..')) {
                            continue;
                        }

                        if (! $public->exists($value)) {
                            $missing++;

                            continue;
                        }

                        $target = RespondentFiles::folder((int) $copy->form_id).'/'.substr($value, strlen($legacy));

                        if ($apply) {
                            $private->put($target, $public->get($value));
                            if (! $private->exists($target) || $private->size($target) !== $public->size($value)) {
                                $this->error("Copy check failed for submission {$copy->id}; left in place.");

                                continue;
                            }
                            $data[$fieldId] = $target;
                            $changed = true;
                        }
                        $moved++;
                    }

                    if ($apply && $changed) {
                        $old = is_array($copy->data) ? $copy->data : [];
                        $copy->forceFill(['data' => $data])->save();

                        foreach ($old as $fieldId => $value) {
                            if (($data[$fieldId] ?? null) !== $value && is_string($value)) {
                                $public->delete($value);
                            }
                        }
                    }
                }
            });

        $this->line(($apply ? 'Moved' : 'Would move')." {$moved} file(s) to the private disk; {$missing} referenced file(s) were not on the public disk.");

        return self::SUCCESS;
    }
}
