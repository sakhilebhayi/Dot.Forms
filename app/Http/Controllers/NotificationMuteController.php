<?php

namespace App\Http\Controllers;

use App\Models\Form;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * "Stop these emails for this form" (EA-4, E-02). The link in each email is signed for
 * one person and one form. Opening it only asks; the button confirms -- mail scanners
 * open links on their own, and must not switch anyone's emails off.
 */
class NotificationMuteController extends Controller
{
    public function show(int $form, int $user): View
    {
        $record = Form::withoutTeamScope()->findOrFail($form);

        return view('forms.mute', ['form' => $record, 'done' => false]);
    }

    public function store(int $form, int $user): View
    {
        /** @var Form $record */
        $record = Form::withoutTeamScope()->findOrFail($form);
        User::query()->findOrFail($user);

        DB::table('form_notification_mutes')->insertOrIgnore(['form_id' => $record->id, 'user_id' => $user, 'created_at' => now()]);

        return view('forms.mute', ['form' => $record, 'done' => true]);
    }
}
