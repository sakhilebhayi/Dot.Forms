<?php

namespace App\Actions\Jetstream;

use App\Models\Form;
use App\Models\Team;
use Laravel\Jetstream\Contracts\DeletesTeams;

class DeleteTeam implements DeletesTeams
{
    /**
     * Delete the given team.
     */
    public function delete(Team $team): void
    {
        // EA-3 (D-02): forms are deleted one by one first, so each copy's files and each
        // form's private folder go too; the database cascade alone would leave them.
        Form::withoutTeamScope()->where('team_id', $team->id)->get()->each->delete();

        $team->purge();
    }
}
