<?php

namespace App\Livewire\Forms;

use App\Models\FormTemplate;
use App\Models\Team;
use App\Services\FormTemplateService;
use App\Services\InfoDot\CompanyJourney;
use App\Services\TemplateUses;
use App\Support\FormTemplates;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Master templates (R-30 Phase 3): the built-in library grouped by business
 * function, and the organisation's own saved masters. Using one creates a
 * draft and opens it in the press — nothing publishes by itself.
 */
class Templates extends Component
{
    public Team $team;

    /** T5: words to find a template by (name, description, group or a question). */
    public string $search = '';

    /** T5: the company template being renamed or described, and the words being typed for it. */
    public ?int $editingId = null;

    public string $editName = '';

    public string $editDescription = '';

    /** The built-in template an InfoDot process step named (?template=<slug>), shown first. */
    #[Locked]
    public ?string $suggested = null;

    public function mount(Team $team): void
    {
        Gate::authorize('view', $team);

        $this->team = $team;

        $slug = request()->query('template');
        $this->suggested = is_string($slug) && FormTemplates::find($slug) !== null ? $slug : null;
    }

    public function useTemplate(string $slug): void
    {
        Gate::authorize('canCreateForm', $this->team);

        $payload = FormTemplates::find($slug);

        abort_if($payload === null, 404);

        $form = app(FormTemplateService::class)->instantiate($payload, $this->team, Auth::user());
        app(TemplateUses::class)->record(Auth::user(), $this->team, TemplateUses::LIBRARY, $slug);

        session()->flash('status', 'Drafted from the "'.$payload['name'].'" template — set it, then publish.');

        $this->redirectRoute('teams.forms.builder', ['team' => $this->team, 'form' => $form]);
    }

    public function useTeamTemplate(int $templateId): void
    {
        Gate::authorize('canCreateForm', $this->team);

        $template = FormTemplate::query()
            ->where('team_id', $this->team->id)
            ->findOrFail($templateId);

        $form = app(FormTemplateService::class)->instantiate($template->payload, $this->team, Auth::user());
        app(TemplateUses::class)->record(Auth::user(), $this->team, TemplateUses::COMPANY, (string) $template->id);

        session()->flash('status', 'Drafted from your "'.$template->name.'" template.');

        $this->redirectRoute('teams.forms.builder', ['team' => $this->team, 'form' => $form]);
    }

    public function editTeamTemplate(int $templateId): void
    {
        Gate::authorize('canEditForm', $this->team);

        $template = FormTemplate::query()->where('team_id', $this->team->id)->findOrFail($templateId);

        $this->editingId = $template->id;
        $this->editName = $template->name;
        $this->editDescription = (string) $template->description;
        $this->resetErrorBag();
    }

    public function saveTeamTemplate(): void
    {
        Gate::authorize('canEditForm', $this->team);

        $this->validate([
            'editName' => ['required', 'string', 'max:160'],
            'editDescription' => ['nullable', 'string', 'max:300'],
        ], attributes: ['editName' => 'name', 'editDescription' => 'description']);

        $template = FormTemplate::query()->where('team_id', $this->team->id)->findOrFail((int) $this->editingId);
        $name = trim($this->editName);
        $payload = $template->payload;
        // A draft takes its title from the payload: where it carried the template's old name, it follows the new one. A
        // template saved from the press under a name of its own keeps the form's title, as before.
        if (($payload['name'] ?? null) === $template->name) {
            $payload['name'] = $name;
        }

        $template->update(['name' => $name, 'description' => trim($this->editDescription) ?: null, 'payload' => $payload]);

        $this->cancelEdit();
        session()->flash('status', 'Saved. Forms already made from it are untouched.');
    }

    public function cancelEdit(): void
    {
        $this->reset('editingId', 'editName', 'editDescription');
        $this->resetErrorBag();
    }

    public function deleteTeamTemplate(int $templateId): void
    {
        Gate::authorize('canEditForm', $this->team);

        FormTemplate::query()
            ->where('team_id', $this->team->id)
            ->whereKey($templateId)
            ->delete();

        session()->flash('status', 'Template removed. Forms already made from it are untouched.');
    }

    public function render()
    {
        $words = $this->words();
        $builtIns = collect(FormTemplates::published())
            ->filter(fn (array $template) => $this->matches($words, [$template['name'], $template['description'] ?? '', $template['group'] ?? '', ...array_column($template['fields'] ?? [], 'label')]));
        $teamTemplates = FormTemplate::query()->where('team_id', $this->team->id)->orderBy('name')->get()
            ->filter(fn (FormTemplate $template) => $this->matches($words, [$template->name, (string) $template->description, ...array_column($template->payload['fields'] ?? [], 'label')]));

        $journey = $words === [] ? app(CompanyJourney::class)->for(Auth::user(), $this->team) : null;

        return view('livewire.forms.templates', [
            'journey' => $journey,
            'forYou' => $journey !== null ? FormTemplates::forStage($journey['stage']) : [],
            'canEdit' => Gate::allows('canEditForm', $this->team),
            'suggestedTemplate' => $this->suggested !== null ? FormTemplates::find($this->suggested) : null,
            'builtIns' => $builtIns->groupBy('group', preserveKeys: true),
            'teamTemplates' => $teamTemplates,
            'recent' => $words === [] ? app(TemplateUses::class)->recent(Auth::user(), $this->team) : [],
            'found' => $builtIns->count() + $teamTemplates->count(),
        ]);
    }

    /** @return list<string> */
    private function words(): array
    {
        return array_values(array_filter(preg_split('/\s+/', mb_strtolower(trim(mb_substr($this->search, 0, 80)))) ?: []));
    }

    /**
     * Every word is found somewhere in the template's text.
     *
     * @param  list<string>  $words
     * @param  list<string|null>  $texts
     */
    private function matches(array $words, array $texts): bool
    {
        $haystack = mb_strtolower(implode(' ', array_map('strval', $texts)));

        foreach ($words as $word) {
            if (! str_contains($haystack, $word)) {
                return false;
            }
        }

        return true;
    }
}
