<?php

namespace App\Livewire;

use App\Models\Form;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The notification list (EA-4, E-06): what arrived, read or unread, with mark-read and
 * mark-all-read, and the forms whose emails this person stopped (switchable back on).
 */
#[Layout('components.layouts.app')]
class Notifications extends Component
{
    use WithPagination;

    public function markRead(string $id): void
    {
        Auth::user()->notifications()->whereKey($id)->update(['read_at' => now()]);
    }

    public function markAllRead(): void
    {
        Auth::user()->unreadNotifications()->update(['read_at' => now()]);
    }

    public function unmute(int $formId): void
    {
        DB::table('form_notification_mutes')->where('form_id', $formId)->where('user_id', Auth::id())->delete();
    }

    public function render()
    {
        $user = Auth::user();
        $mutedIds = DB::table('form_notification_mutes')->where('user_id', $user->id)->pluck('form_id');

        return view('livewire.notifications', [
            'notifications' => $user->notifications()->latest()->paginate(20),
            'unread' => $user->unreadNotifications()->count(),
            'muted' => Form::withoutTeamScope()->whereIn('id', $mutedIds)->get(['id', 'title']),
        ])->title('Notifications');
    }
}
