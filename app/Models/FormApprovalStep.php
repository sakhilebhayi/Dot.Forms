<?php

namespace App\Models;

use Database\Factories\FormApprovalStepFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One step of a form's approval chain: a label and the named people who may decide it.
 *
 * @property int $id
 * @property int $form_id
 * @property int $position
 * @property string $label
 * @property list<int> $approver_ids
 */
class FormApprovalStep extends Model
{
    /** @use HasFactory<FormApprovalStepFactory> */
    use HasFactory;

    /** The most steps a chain may have. */
    public const MAX_STEPS = 5;

    /** The most people one step may name. */
    public const MAX_APPROVERS = 5;

    /** @var list<string> */
    protected $fillable = [
        'form_id',
        'position',
        'label',
        'approver_ids',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'approver_ids' => 'array',
        ];
    }

    /** @return BelongsTo<Form, $this> */
    public function form(): BelongsTo
    {
        return $this->belongsTo(Form::class);
    }
}
