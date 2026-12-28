<?php

namespace App\Livewire\Forms;

use App\Jobs\GenerateAiFormBlueprintJob;
use App\Models\AiSuggestion;
use App\Models\Form;
use App\Models\Team;
use App\Support\AiResults;
use App\Support\FieldTypes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('components.layouts.app')]
class AiBuilder extends Component
{
    public Team $team;

    public string $prompt = '';

    public string $title = 'Generated Form';

    public ?string $description = null;

    public array $fields = [];

    public bool $generated = false;

    /** Token of a queued draft this page is waiting for. */
    #[Locked]
    public ?string $awaiting = null;

    public function mount(Team $team): void
    {
        Gate::authorize('view', $team);
        Gate::authorize('canCreateForm', $team);

        $this->team = $team;
    }

    public function generate(): void
    {
        $this->validate([
            'prompt' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        // EA-2 (S-12): each generation is a paid call to the AI provider.
        $limiterKey = 'ai-generate:'.Auth::id();
        if (RateLimiter::tooManyAttempts($limiterKey, 10)) {
            $this->addError('prompt', 'That is the limit of ten drafts an hour. Please try again later.');

            return;
        }
        RateLimiter::hit($limiterKey, 3600);

        // EA-6 (P-06): with a provider key the call can take 20 s, so it runs on the `ai`
        // queue and this page polls for it; without one the draft is instant and runs inline.
        if (AiResults::shouldQueue()) {
            $this->awaiting = AiResults::open((int) Auth::id());
            GenerateAiFormBlueprintJob::dispatch($this->prompt, $this->awaiting);

            return;
        }

        /** @var array<string, mixed> $result */
        // (dispatchSync() returns the job's exit code, not its result, so call the handler.)
        $result = app()->call([new GenerateAiFormBlueprintJob($this->prompt), 'handle']);

        $this->applyBlueprint($result);
    }

    /** Polled while a queued draft is on its way. */
    public function checkGeneration(): void
    {
        if ($this->awaiting === null) {
            return;
        }

        $entry = AiResults::read($this->awaiting, (int) Auth::id());

        if ($entry === null || $entry['status'] === AiResults::FAILED) {
            $this->awaiting = null;
            $this->addError('prompt', 'The draft could not be set. Please try again.');

            return;
        }

        if ($entry['status'] === AiResults::DONE) {
            $this->awaiting = null;
            $this->applyBlueprint((array) $entry['result']);
        }
    }

    /** @param  array<string, mixed>  $result */
    protected function applyBlueprint(array $result): void
    {
        $this->title = (string) ($result['title'] ?? 'Generated Form');
        $this->description = $result['description'] ?? null;
        $this->fields = collect($result['fields'] ?? [])->map(function ($field): array {
            return [
                'type' => (string) ($field['type'] ?? 'text'),
                'label' => (string) ($field['label'] ?? 'Untitled Field'),
                'placeholder' => $field['placeholder'] ?? null,
                'required' => (bool) ($field['required'] ?? false),
                'options' => is_array($field['options'] ?? null) ? $field['options'] : [],
                'helper_text' => $field['helper_text'] ?? null,
            ];
        })->values()->all();
        $this->generated = true;
    }

    public function addField(): void
    {
        $this->fields[] = [
            'type' => 'text',
            'label' => 'New Field',
            'placeholder' => null,
            'required' => false,
            'options' => [],
            'helper_text' => null,
        ];
    }

    public function removeField(int $index): void
    {
        unset($this->fields[$index]);
        $this->fields = array_values($this->fields);
    }

    public function saveForm(): void
    {
        $validated = $this->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'fields' => ['required', 'array', 'min:1'],
            'fields.*.type' => ['required', 'string', 'in:'.implode(',', FieldTypes::ALL)],
            'fields.*.label' => ['required', 'string', 'max:255'],
            'fields.*.placeholder' => ['nullable', 'string', 'max:255'],
            'fields.*.required' => ['boolean'],
            'fields.*.helper_text' => ['nullable', 'string', 'max:500'],
        ]);

        $form = Form::query()->create([
            'team_id' => $this->team->id,
            'user_id' => Auth::id(),
            'title' => $validated['title'],
            'slug' => $this->uniqueSlug($validated['title']),
            'description' => $validated['description'] ?? null,
            'settings' => [
                'confirmation_message' => 'Thanks for your submission.',
                'theme' => 'light',
                'brand_color' => '#4f46e5',
                'custom_css' => null,
                'retention_days' => null,
                'consent_required' => false,
                'consent_label' => 'I consent to processing my submitted data.',
                'quiz_enabled' => false,
                'quiz_answer_key' => [],
                'conversational_mode' => false,
                'crm_provider' => 'none',
                'crm_webhook_url' => null,
            ],
            'is_published' => false,
        ]);

        foreach ($validated['fields'] as $index => $field) {
            $rules = [];
            if (! empty($field['required'])) {
                $rules[] = 'required';
            }
            if ($field['type'] === 'email') {
                $rules[] = 'email';
            }
            if ($field['type'] === 'number') {
                $rules[] = 'numeric';
            }

            $form->fields()->create([
                'type' => $field['type'],
                'label' => $field['label'],
                'placeholder' => $field['placeholder'] ?: null,
                'options' => [
                    'choices' => $field['options'] ?? [],
                    'helper_text' => $field['helper_text'] ?? null,
                ],
                'validation_rules' => $rules,
                'order' => $index + 1,
            ]);
        }

        AiSuggestion::query()->create([
            'form_id' => $form->id,
            'field_id' => null,
            'suggestion_type' => 'form_blueprint',
            'content' => [
                'prompt' => $this->prompt,
                'title' => $validated['title'],
                'fields_count' => count($validated['fields']),
            ],
            'applied_at' => now(),
        ]);

        $this->redirectRoute('teams.forms.builder', ['team' => $this->team, 'form' => $form]);
    }

    protected function uniqueSlug(string $title): string
    {
        // Room for a number at the end: the column holds 255 characters and MariaDB refuses more.
        $base = mb_substr(Str::slug($title), 0, 240) ?: 'form';
        $slug = $base;
        $counter = 1;

        // slugs are unique across all teams (see forms table migration), so
        // this check must bypass Form's per-team scope.
        while (Form::withoutTeamScope()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$counter;
            $counter++;
        }

        return $slug;
    }

    /** EA-1 (S-05): re-check access on every request, not only when the page first loads. */
    public function hydrate(): void
    {
        Gate::authorize('view', $this->team);
        Gate::authorize('canCreateForm', $this->team);
    }

    public function render()
    {
        return view('livewire.forms.ai-builder');
    }
}
