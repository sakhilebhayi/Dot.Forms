<?php

namespace App\Services\InfoDot;

use App\Models\Form;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Contracts\RecordsProvider;
use Dot\Connect\Jwt\Pass;

/**
 * GET /api/connect/v1/records?type=form: the business's published forms that the person asking may manage here, so they
 * can pick one in InfoDot to start a business process (knowledge to execution, Phase 3). Only a reference leaves: the
 * form's number and title, never a question or an answer.
 */
class FormsRecords implements RecordsProvider
{
    public const TYPE = 'form';

    public function records(string $companyUuid, array $query, Pass $pass): ?array
    {
        if ($query['type'] !== self::TYPE) {
            return null;
        }

        $team = Team::where('infodot_team_uuid', $companyUuid)->first();
        $person = $pass->personUuid !== null ? User::where('infodot_user_uuid', $pass->personUuid)->first() : null;

        if ($team === null || $person === null || ! $person->belongsToTeam($team)) {
            return [];
        }

        return Form::withoutTeamScope()
            ->where('team_id', $team->id)
            ->where('is_published', true)
            ->whereNull('archived_at')
            ->when($query['search'] !== '', fn ($q) => $q->where('title', 'like', '%'.addcslashes($query['search'], '%_\\').'%'))
            ->latest('id')
            ->limit(200)
            ->get()
            ->filter(fn (Form $form) => $form->canManageSubmissionsBy($person))
            ->take($query['limit'])
            ->map(fn (Form $form) => ['uuid' => (string) $form->id, 'type' => self::TYPE, 'label' => $form->title])
            ->values()
            ->all();
    }
}
