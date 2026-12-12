<?php

namespace App\Services\InfoDot;

use App\Models\Form;
use App\Models\FormSubmission;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Contracts\SummaryProvider;
use Dot\Connect\Jwt\Pass;
use Illuminate\Database\Eloquent\Builder;

/**
 * GET /api/connect/v1/summary in Dot.Forms (R-81): counts of a business's forms and of the responses to the forms a person
 * may manage, so Dot.Brains can say "six responses are waiting" without reading one. Totals only: no answer, no name, no
 * form title. Only for a person in the business; a platform acting as itself gets nothing.
 */
class FormsSummary implements SummaryProvider
{
    public function summary(string $companyUuid, Pass $pass): ?array
    {
        if (! $pass->isForPerson() || $pass->companyUuid !== $companyUuid) {
            return null;
        }

        $team = Team::where('infodot_team_uuid', $companyUuid)->first();
        $person = User::where('infodot_user_uuid', $pass->personUuid)->first();

        if ($team === null || $person === null || ! $person->belongsToTeam($team)) {
            return null;
        }

        $forms = Form::withoutTeamScope()->where('team_id', $team->id)->whereNull('archived_at')->with('team')->get();
        $managed = $forms->filter(fn (Form $form) => $form->canManageSubmissionsBy($person))->pluck('id');
        $responses = fn (): Builder => FormSubmission::query()->whereIn('form_id', $managed);

        return [
            'forms_published' => $forms->where('is_published', true)->count(),
            'forms_not_published_yet' => $forms->where('is_published', false)->count(),
            'responses_new' => $responses()->where('status', 'new')->count(),
            'responses_in_review' => $responses()->where('status', 'in_review')->count(),
            'responses_open_given_to_this_person' => $responses()->whereIn('status', ['new', 'in_review'])->where('assigned_to', $person->id)->count(),
            'responses_in_the_last_7_days' => $responses()->where('created_at', '>=', now()->subDays(7))->count(),
            'responses_in_the_last_30_days' => $responses()->where('created_at', '>=', now()->subDays(30))->count(),
        ];
    }
}
