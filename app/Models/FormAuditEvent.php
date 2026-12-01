<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * One thing someone did with respondents' personal data (EA-3, D-06): an export, a
 * download, a deletion, an erasure, a retention sweep, a stamp. Records ids and counts,
 * never the answers themselves.
 *
 * @property int $id
 * @property int $team_id
 * @property int|null $form_id
 * @property int|null $user_id
 * @property string $action
 * @property array<string, mixed>|null $meta
 * @property Carbon|null $created_at
 * @property-read User|null $user
 */
class FormAuditEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['team_id', 'form_id', 'user_id', 'action', 'meta'];

    protected function casts(): array
    {
        return ['meta' => 'array', 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @param array<string, mixed> $meta */
    public static function record(int $teamId, ?int $formId, string $action, array $meta = []): void
    {
        static::query()->create([
            'team_id' => $teamId,
            'form_id' => $formId,
            'user_id' => Auth::id(),
            'action' => $action,
            'meta' => $meta === [] ? null : $meta,
        ]);
    }
}
