<?php

namespace App\Models;

use App\Services\InfoDot\FormsWorkReceiver;
use Dot\Connect\Work\WorkUpdates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A step of a business process in InfoDot that is done here as a form (work contract 0.4.2): the source names the step,
 * the form is the one made for it, and published_by is who last published it. Read only by the work receiver and the
 * builder's notice, both of which filter by team or form themselves.
 *
 * @property int $id
 * @property int $team_id
 * @property string $source
 * @property int|null $form_id
 * @property int|null $published_by
 * @property string|null $link
 * @property string|null $context
 * @property Carbon|null $created_at
 * @property-read Form|null $form
 */
class FormsInfoDotWork extends Model
{
    protected $table = 'forms_infodot_work';

    protected $guarded = ['id'];

    /**
     * Where InfoDot explains this step: only a step InfoDot sent, on the site its own link leads to. InfoDot decides there who
     * may read it; nothing about the work goes along.
     */
    public function stepHelpUrl(): ?string
    {
        if (preg_match('/^infodot:process-step:([0-9a-f-]{36})$/', (string) $this->source, $step) !== 1) {
            return null;
        }

        $site = parse_url((string) $this->link);

        return is_array($site) && ($site['scheme'] ?? null) === 'https' && isset($site['host']) ? 'https://'.$site['host'].'/steps/'.$step[1].'/help' : null;
    }

    /**
     * Tell InfoDot where the step behind this form stands, straight after the response. The rows are found now, because
     * a deleted form's rows lose their form_id. A failure is left for InfoDot's own check.
     */
    public static function reportFor(int $formId): void
    {
        $ids = self::where('form_id', $formId)->pluck('id')->all();

        if ($ids === []) {
            return;
        }

        dispatch(function () use ($ids) {
            self::whereKey($ids)->get()
                ->each(fn (self $work) => app(WorkUpdates::class)->tryReport($work->source, FormsWorkReceiver::receipt($work)));
        })->afterResponse();
    }

    /** @return BelongsTo<Form, $this> */
    public function form(): BelongsTo
    {
        // The receiver runs without a signed-in person, and a report may run for someone in another company.
        return $this->belongsTo(Form::class)->withoutGlobalScope('team');
    }
}
