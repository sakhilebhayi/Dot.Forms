<?php

namespace App\Livewire\Forms;

use App\Models\Form;
use App\Models\FormExport;
use App\Models\Team;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/** EA-6 (P-02): the person's recent exports for this form, with a signed link once built. */
class ExportStatus extends Component
{
    #[Locked]
    public Team $team;

    #[Locked]
    public Form $form;

    public function mount(Team $team, Form $form): void
    {
        $this->team = $team;
        $this->form = $form;
        $this->authorizeView();
    }

    public function hydrate(): void
    {
        $this->authorizeView();
    }

    protected function authorizeView(): void
    {
        $user = Auth::user();

        abort_unless($user !== null, 403);
        Gate::forUser($user)->authorize('view', $this->team);
        $this->form->assertBelongsToTeam($this->team);
        abort_unless($this->form->canViewSubmissionsBy($user), 403);
    }

    #[On('export-requested')]
    public function refreshList(): void {}

    protected function exports()
    {
        return FormExport::query()
            ->where('form_id', $this->form->id)
            ->where('user_id', Auth::id())
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest()
            ->limit(5)
            ->get()
            ->map(fn (FormExport $export) => [
                'id' => $export->id,
                'format' => strtoupper($export->format),
                'status' => $export->status,
                'rows' => $export->row_count,
                'url' => $export->isReady()
                    ? URL::temporarySignedRoute('teams.forms.exports.download', now()->addMinutes((int) config('dotforms.exports.link_minutes', 15)), [
                        'team' => $this->team->id,
                        'form' => $this->form->id,
                        'export' => $export->id,
                    ])
                    : null,
            ]);
    }

    public function render()
    {
        $exports = $this->exports();

        return view('livewire.forms.export-status', [
            'exports' => $exports,
            'waiting' => $exports->contains('status', FormExport::PENDING),
        ]);
    }
}
