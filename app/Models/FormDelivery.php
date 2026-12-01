<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One copy's delivery to one connected service (EA-4, E-08).
 *
 * @property int $id
 * @property int $form_id
 * @property int $form_submission_id
 * @property string $integration_type
 * @property string $status
 * @property int $attempts
 * @property int|null $last_status_code
 * @property string|null $last_error
 * @property Carbon|null $delivered_at
 */
class FormDelivery extends Model
{
    public const PENDING = 'pending';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    public const BLOCKED = 'blocked';

    protected $fillable = ['form_id', 'form_submission_id', 'integration_type', 'status', 'attempts', 'last_status_code', 'last_error', 'delivered_at'];

    protected function casts(): array
    {
        return ['delivered_at' => 'datetime', 'attempts' => 'integer', 'last_status_code' => 'integer'];
    }
}
