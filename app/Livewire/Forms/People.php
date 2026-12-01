<?php

namespace App\Livewire\Forms;

use App\Models\Form;
use App\Models\FormAuditEvent;
use App\Models\FormSubmission;
use App\Models\Team;
use App\Support\AnswerFormatter;
use App\Support\AnswerSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Respondents' data (EA-3, D-03): one person asks the company what it holds about them,
 * or asks for it to be erased (POPIA ss 23-24). The company owner or an administrator
 * finds every copy across the company's forms that mentions the person (an email address
 * or a name), exports them as one file, or erases them, files included. Every search
 * result count, export and erasure is recorded in the audit trail shown below.
 */
#[Layout('components.layouts.app')]
class People extends Component
{
    #[Locked]
    public Team $team;

    public string $term = '';

    public string $confirmErase = '';

    public function mount(Team $team): void
    {
        $this->team = $team;
        $this->authorizeData();
    }

    public function hydrate(): void
    {
        $this->authorizeData();
    }

    /** Owner or administrator: the people who answer for the company's personal data. */
    protected function authorizeData(): void
    {
        $user = Auth::user();

        abort_unless($user !== null, 403);
        Gate::forUser($user)->authorize('view', $this->team);
        abort_unless($user->ownsTeam($this->team) || $user->hasTeamPermission($this->team, 'delete'), 403);
    }

    /** @return Builder<FormSubmission>|null */
    protected function matches(): ?Builder
    {
        $term = trim($this->term);

        if (mb_strlen($term) < 3) {
            return null;
        }

        $formIds = Form::withoutTeamScope()->where('team_id', $this->team->id)->pluck('id');

        return AnswerSearch::apply(FormSubmission::query()->whereIn('form_id', $formIds), $term);
    }

    public function export(): ?StreamedResponse
    {
        $this->authorizeData();
        $query = $this->matches();

        if ($query === null) {
            return null;
        }

        $copies = $query->with('form.fields')->orderBy('id')->get();
        FormAuditEvent::record((int) $this->team->id, null, 'person.exported', ['copies' => $copies->count()]);

        $payload = [
            'company' => $this->team->name,
            'exported_at' => now()->toIso8601String(),
            'search' => $this->term,
            'copies' => $copies->map(fn (FormSubmission $copy) => [
                'form' => $copy->form?->title,
                'copy' => sprintf('FRM-%03d/%d', $copy->form_id, $copy->id),
                'submitted_at' => $copy->submitted_at?->toIso8601String(),
                'consent' => $copy->consent_at ? ['given_at' => $copy->consent_at->toIso8601String(), 'wording' => $copy->consent_text] : null,
                'answers' => $this->answers($copy),
                'ip_address' => $copy->ip_address,
                'browser' => $copy->user_agent,
            ])->all(),
        ];

        return response()->streamDownload(
            fn () => print (json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            'respondent-data-'.now()->format('Ymd-His').'.json',
            ['Content-Type' => 'application/json']
        );
    }

    public function erase(): void
    {
        $this->authorizeData();
        $this->resetErrorBag();
        $query = $this->matches();

        if ($query === null) {
            return;
        }

        if (trim($this->confirmErase) !== 'ERASE') {
            $this->addError('confirmErase', 'Type ERASE to confirm. This cannot be undone.');

            return;
        }

        $erased = 0;
        $query->orderBy('id')->chunkById(200, function (Collection $copies) use (&$erased): void {
            $copies->each->delete();
            $erased += $copies->count();
        });

        FormAuditEvent::record((int) $this->team->id, null, 'person.erased', ['copies' => $erased]);
        $this->reset('confirmErase');
        session()->flash('status', "Erased {$erased} ".str('copy')->plural($erased).', files and signatures included. Backups roll over within their retention period.');
    }

    /** @return array<string, string> label => answer */
    protected function answers(FormSubmission $copy): array
    {
        $out = [];

        foreach ($copy->form->fields ?? [] as $field) {
            if (array_key_exists($field->id, (array) $copy->data)) {
                $out[$field->label] = AnswerFormatter::format($copy->data[$field->id]);
            }
        }

        return $out;
    }

    public function render()
    {
        $query = $this->matches();
        $found = $query ? $query->with('form')->latest('submitted_at')->limit(200)->get() : collect();

        return view('livewire.forms.people', [
            'found' => $found,
            'searched' => $query !== null,
            'events' => FormAuditEvent::query()->with('user')->where('team_id', $this->team->id)->latest('id')->limit(30)->get(),
            'formTitles' => Form::withoutTeamScope()->where('team_id', $this->team->id)->pluck('title', 'id'),
        ]);
    }
}
