<?php

namespace App\Support;

use App\Models\Form;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who hears about a new copy (EA-4, E-02): the form's creator and the members with an
 * owner or editor role on the form -- only while they are in the company -- minus anyone
 * who chose "stop emails for this form". If none of them is left (the creator moved on),
 * the company owner hears instead, so a copy is never lodged in silence.
 */
final class SubmissionRecipients
{
    /** @return Collection<int, User> */
    public static function for(Form $form): Collection
    {
        $team = $form->team;
        if ($team === null) {
            return collect();
        }

        $ids = collect([(int) $form->user_id])
            ->merge($form->userRoles()->whereIn('role', ['owner', 'editor'])->pluck('user_id'))
            ->filter()->unique();

        $members = User::query()->whereIn('id', $ids)->get()
            ->filter(fn (User $user) => $user->belongsToTeam($team));

        if ($members->isEmpty() && $team->owner) {
            $members = collect([$team->owner]);
        }

        $muted = DB::table('form_notification_mutes')->where('form_id', $form->id)->pluck('user_id')->map(fn ($id) => (int) $id)->all();

        return $members->reject(fn (User $user) => in_array((int) $user->id, $muted, true))->values();
    }
}
