<?php

namespace App\Jobs;

use App\Exports\FormSubmissionsExport;
use App\Models\Form;
use App\Models\FormExport;
use App\Support\RespondentFiles;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Excel;
use Maatwebsite\Excel\Facades\Excel as ExcelFacade;
use Throwable;

/**
 * Builds a queued export (EA-6, P-02), off the web request. CSV is written row by row from
 * chunked reads into a spooled stream, so memory stays flat however many copies there are;
 * XLSX goes through the spreadsheet writer, still reading in chunks. Each chunk is a short
 * read, so the SQLite write lock is never held. The cron worker kills a job at 90 s, so
 * this one declares 85 and records a failure rather than dying silently.
 */
class BuildSubmissionsExportJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 85;

    public function __construct(public string $exportId)
    {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $export = FormExport::query()->find($this->exportId);

        if ($export === null || $export->status !== FormExport::PENDING) {
            return;
        }

        /** @var Form|null $form */
        $form = Form::withoutTeamScope()->with('fields')->find($export->form_id);

        if ($form === null) {
            $this->failed(null);

            return;
        }

        $source = (new FormSubmissionsExport($form, (array) $export->field_ids, (int) config('dotforms.exports.chunk', 500)))->snapshot();
        $disk = RespondentFiles::disk();
        $extension = $export->format === 'xlsx' ? 'xlsx' : 'csv';
        $path = 'exports/'.$export->team_id.'/'.$export->id.'.'.$extension;
        $rows = 0;

        if ($extension === 'csv') {
            $stream = fopen('php://temp/maxmemory:1048576', 'w+');
            fputcsv($stream, $source->headings(), ',', '"', '');
            $source->query()->chunkByIdDesc($source->chunkSize(), function ($copies) use ($stream, $source, &$rows): void {
                foreach ($copies as $copy) {
                    fputcsv($stream, $source->map($copy), ',', '"', '');
                    $rows++;
                }
            }, 'id');
            rewind($stream);
            Storage::disk($disk)->writeStream($path, $stream);
            fclose($stream);
        } else {
            $rows = $source->query()->count();
            ExcelFacade::store($source, $path, $disk, Excel::XLSX);
        }

        $export->forceFill([
            'status' => FormExport::READY,
            'path' => $path,
            'row_count' => $rows,
            'completed_at' => now(),
            'expires_at' => now()->addHours((int) config('dotforms.exports.ttl_hours', 24)),
        ])->save();
    }

    public function failed(?Throwable $exception): void
    {
        FormExport::query()->whereKey($this->exportId)->update(['status' => FormExport::FAILED]);
    }
}
