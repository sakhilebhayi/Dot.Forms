<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $form_id
 * @property string $type
 * @property string $url
 * @property string $status
 * @property string|null $signing_secret
 */
class FormIntegration extends Model
{
    protected $fillable = [
        'form_id', 'type', 'url', 'status', 'rejected_reason', 'proposed_by', 'reviewed_by', 'reviewed_at',
    ];

    protected $casts = [
        'reviewed_at' => 'datetime',
        // EA-4 (S-10): the key that signs this integration's deliveries, encrypted at rest.
        'signing_secret' => 'encrypted',
    ];

    protected $hidden = ['signing_secret'];

    protected static function booted(): void
    {
        static::creating(function (FormIntegration $integration): void {
            $integration->signing_secret ??= Str::random(48);
        });
    }

    /**
     * @return BelongsTo<Form, $this>
     */
    public function form(): BelongsTo
    {
        return $this->belongsTo(Form::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
