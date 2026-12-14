<?php

namespace App\Models;

use App\Support\AnswerSearch;
use App\Support\RespondentFiles;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $form_id
 * @property Carbon|null $created_at
 * @property Carbon|null $submitted_at
 * @property Carbon|null $consent_at
 * @property string|null $consent_text
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property Carbon|null $decided_at
 * @property string|null $decision
 * @property string|null $client_token
 * @property int|null $quiz_score
 * @property int|null $quiz_max_score
 * @property array<int|string, mixed>|null $data
 * @property string|null $search_text
 * @property-read User|null $decider
 * @property-read User|null $assignee
 */
class FormSubmission extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    /** The desk's working states (R-30 Phase 4). */
    public const STATUSES = ['new', 'in_review', 'actioned', 'closed'];

    public const STATUS_LABELS = [
        'new' => 'New',
        'in_review' => 'In review',
        'actioned' => 'Actioned',
        'closed' => 'Closed',
    ];

    protected $fillable = [
        'form_id',
        'user_id',
        'data',
        'submitted_at',
        'completion_seconds',
        'quiz_score',
        'quiz_max_score',
        'ip_address',
        'user_agent',
        'status',
        'assigned_to',
        'internal_note',
        'client_token',
        'decision',
        'decided_by',
        'decided_at',
        'consent_at',
        'consent_text',
    ];

    protected static function booted(): void
    {
        // EA-6 (F-06): the searchable text follows the answers on every write.
        static::saving(function (FormSubmission $copy): void {
            if ($copy->isDirty('data') || ! array_key_exists('search_text', $copy->getAttributes())) {
                $copy->setAttribute('search_text', AnswerSearch::textFor(is_array($copy->data) ? $copy->data : null));
            }
        });

        // EA-3 (D-02): a copy's files and signature go with it. Every deletion path
        // (desk, retention, erasure, form or team deletion) deletes models one by one so
        // this always runs.
        static::deleted(function (FormSubmission $copy): void {
            RespondentFiles::deleteFor($copy);
        });
    }

    /** The desk's approval stamp outcomes (R-30 leftovers). */
    public const DECISIONS = ['approved', 'rejected'];

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /**
     * The approval chain this copy came in under, in order (approval chains A2). Empty: the single stamp.
     *
     * @return HasMany<SubmissionApproval, $this>
     */
    public function approvals(): HasMany
    {
        return $this->hasMany(SubmissionApproval::class)->orderBy('position');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'data' => 'array',
            'submitted_at' => 'datetime',
            'decided_at' => 'datetime',
            'consent_at' => 'datetime',
            'completion_seconds' => 'integer',
            'quiz_score' => 'integer',
            'quiz_max_score' => 'integer',
        ];
    }

    /**
     * Get the form this submission belongs to.
     */
    /** @return BelongsTo<Form, $this> */
    public function form(): BelongsTo
    {
        return $this->belongsTo(Form::class);
    }

    /**
     * Get the user who submitted this response.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
