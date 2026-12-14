<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One step of the approval chain a copy came in under, with its decision. The label and the people are a snapshot of
 * the form's step at that moment. Decisions are taken in A2; A1 only creates the table.
 *
 * @property int $id
 * @property int $form_submission_id
 * @property int $position
 * @property string $label
 * @property list<int> $approver_ids
 * @property string|null $decision
 * @property string|null $reason
 * @property int|null $decided_by
 */
class SubmissionApproval extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'form_submission_id',
        'position',
        'label',
        'approver_ids',
        'decision',
        'reason',
        'decided_by',
        'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'approver_ids' => 'array',
            'decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<FormSubmission, $this> */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(FormSubmission::class, 'form_submission_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
