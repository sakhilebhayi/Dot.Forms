<?php

namespace App\Models;

use App\Support\RespondentFiles;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * One queued export of a form's copies (EA-6, P-02): who asked, which columns, where the
 * file is once it is built, and when it stops being available. The file sits on the
 * private disk and leaves only through the signed, owner-checked download route.
 *
 * @property string $id
 * @property int $team_id
 * @property int $form_id
 * @property int $user_id
 * @property string $format
 * @property array<int, int> $field_ids
 * @property string $status
 * @property string|null $path
 * @property int|null $row_count
 * @property Carbon|null $completed_at
 * @property Carbon|null $expires_at
 */
class FormExport extends Model
{
    use HasUuids;

    public const PENDING = 'pending';

    public const READY = 'ready';

    public const FAILED = 'failed';

    /** Requests a person may have waiting at once, per form. */
    public const MAX_PENDING = 3;

    protected $fillable = ['team_id', 'form_id', 'user_id', 'format', 'field_ids', 'status', 'path', 'row_count', 'completed_at', 'expires_at'];

    protected function casts(): array
    {
        return ['field_ids' => 'array', 'completed_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    /** @return BelongsTo<Form, $this> */
    public function form(): BelongsTo
    {
        return $this->belongsTo(Form::class)->withoutGlobalScopes();
    }

    public function isReady(): bool
    {
        return $this->status === self::READY && $this->path !== null && ! $this->isExpired();
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function deleteFile(): void
    {
        if ($this->path !== null) {
            Storage::disk(RespondentFiles::disk())->delete($this->path);
        }
    }

    /** Removes expired exports, files and rows. Returns how many. */
    public static function prune(): int
    {
        $count = 0;

        static::query()->where('expires_at', '<', now())->each(function (FormExport $export) use (&$count): void {
            $export->deleteFile();
            $export->delete();
            $count++;
        });

        return $count;
    }
}
