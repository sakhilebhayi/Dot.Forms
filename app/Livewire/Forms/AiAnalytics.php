<?php

namespace App\Livewire\Forms;

use App\Jobs\AnalyzeFormSubmissionsJob;
use App\Models\AiSuggestion;
use App\Models\Form;
use App\Models\Team;
use App\Support\AiResults;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('components.layouts.app')]
class AiAnalytics extends Component
{
    public Team $team;

    public Form $form;

    public array $analysis = [];

    #[Locked]
    public int $limit = 100;

    /** Token of a queued summary this page is waiting for. */
    #[Locked]
    public ?string $awaiting = null;

    public function mount(Team $team, Form $form): void
    {
        Gate::authorize('view', $team);
        Gate::authorize('canViewSubmissions', $team);

        $form->assertBelongsToTeam($team);

        $this->team = $team;
        $this->form = $form->load('fields');
        $this->analysis = [
            'summary' => null,
            'sentiment' => [
                'positive' => 0,
                'neutral' => 0,
                'negative' => 0,
            ],
            'recommendations' => [],
        ];
    }

    public function summarize(): void
    {
        // EA-6 (P-06): queued on `ai` when a provider key makes it slow; polled for.
        if (AiResults::shouldQueue()) {
            $this->awaiting = AiResults::open((int) Auth::id());
            AnalyzeFormSubmissionsJob::dispatch($this->form, $this->limit, $this->awaiting);

            return;
        }

        /** @var array<string, mixed> $result */
        $result = app()->call([new AnalyzeFormSubmissionsJob($this->form, $this->limit), 'handle']);

        $this->applyAnalysis($result);
    }

    /** Polled while a queued summary is on its way. */
    public function checkSummary(): void
    {
        if ($this->awaiting === null) {
            return;
        }

        $entry = AiResults::read($this->awaiting, (int) Auth::id());

        if ($entry === null || $entry['status'] === AiResults::FAILED) {
            $this->awaiting = null;
            session()->flash('status', 'The summary could not be set. Please try again.');

            return;
        }

        if ($entry['status'] === AiResults::DONE) {
            $this->awaiting = null;
            $this->applyAnalysis((array) $entry['result']);
        }
    }

    /** @param  array<string, mixed>  $result */
    protected function applyAnalysis(array $result): void
    {
        $this->analysis = $result;

        AiSuggestion::query()->create([
            'form_id' => $this->form->id,
            'field_id' => null,
            'suggestion_type' => 'submission_analysis',
            'content' => $result,
            'applied_at' => now(),
        ]);
    }

    /** EA-1 (S-05): re-check access on every request, not only when the page first loads. */
    public function hydrate(): void
    {
        Gate::authorize('view', $this->team);
        Gate::authorize('canViewSubmissions', $this->team);
        $this->form->assertBelongsToTeam($this->team);
    }

    public function render()
    {
        return view('livewire.forms.ai-analytics');
    }
}
