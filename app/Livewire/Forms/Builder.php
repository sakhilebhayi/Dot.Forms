<?php

namespace App\Livewire\Forms;

use App\Events\FormBuilderUpdated;
use App\Models\Form;
use App\Models\FormDelivery;
use App\Models\FormIntegration;
use App\Models\FormTemplate;
use App\Models\FormUserRole;
use App\Models\FormVersion;
use App\Models\Team;
use App\Rules\SafeWebhookUrl;
use App\Services\Ai\AiFieldSuggestionEngine;
use App\Services\FormFieldVisibilityEvaluator;
use App\Services\FormTemplateService;
use App\Services\PublicFormCache;
use App\Support\FieldTypes;
use App\Support\FieldWriter;
use App\Support\VideoEmbed;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

#[Layout('components.layouts.app')]
class Builder extends Component
{
    use WithFileUploads;

    public Team $team;

    public Form $form;

    public string $title = '';

    public ?string $description = null;

    public array $settings = [];

    public array $fields = [];

    public $logoUpload;

    public $coverUpload;

    public array $formRoles = [];

    public ?int $selectedMemberId = null;

    public string $selectedMemberRole = 'viewer';

    public array $versions = [];

    public bool $showFieldSettingsModal = false;

    public ?int $editingFieldIndex = null;

    public ?int $selectedVersionId = null;

    public ?string $rejectingIntegrationType = null;

    public string $integrationRejectReason = '';

    /**
     * @var array<int, string>
     */
    public array $fieldTypes = FieldTypes::ALL;

    /** When the master last reached the database, for the press's saved chip. */
    public array $elementImages = [];

    public ?string $lastSavedAt = null;

    #[Locked]
    public string $savedFingerprint = '';

    /** Set only by "Remove the cover"; the stored cover path itself is never client input. */
    #[Locked]
    public bool $coverRemoved = false;

    public function mount(Team $team, Form $form): void
    {
        Gate::authorize('view', $team);

        $form->assertBelongsToTeam($team);

        $user = Auth::user();

        if (! $user || (! Gate::forUser($user)->allows('canEditForm', $team) && ! $form->editableBy($user))) {
            abort(403);
        }

        $this->team = $team;
        $this->form = $form;
        $this->hydrateState();
        $this->savedFingerprint = $this->fingerprint();
    }

    /**
     * EA-1 (S-05): every later request re-checks the right to edit this master, from
     * fresh database state. A Livewire snapshot never expires, so a member removed
     * from the company must not keep working through a page they opened before.
     */
    public function hydrate(): void
    {
        $user = Auth::user();

        abort_unless($user !== null, 403);
        Gate::forUser($user)->authorize('view', $this->team);
        $this->form->assertBelongsToTeam($this->team);

        abort_unless(Gate::forUser($user)->allows('canEditForm', $this->team) || $this->form->editableBy($user), 403);
    }

    public function addField(string $type): void
    {
        Gate::authorize('canEditForm', $this->team);

        if (! in_array($type, $this->fieldTypes, true)) {
            return;
        }

        $this->fields[] = [
            'id' => null,
            'key' => (string) Str::uuid(),
            'type' => $type,
            'label' => FieldTypes::label($type),
            'placeholder' => null,
            'options' => '',
            'default_value' => null,
            'body' => null,
            'video_url' => null,
            'image_path' => null,
            'rows' => '',
            'formula' => null,
            'required' => false,
            'helper_text' => null,
            'conditional_logic' => null,
            'visibility_rule' => ['trigger_field_key' => null, 'operator' => 'equals', 'value' => ''],
            'visibility' => ['logic' => 'all', 'rules' => []],
        ];
    }

    /** Logic v2: one more visibility rule on the field being edited. */
    public function addVisibilityRule(int $index): void
    {
        if (! isset($this->fields[$index])) {
            return;
        }

        $rules = $this->fields[$index]['visibility']['rules'] ?? [];

        if (count($rules) >= 10) {
            return;
        }

        $rules[] = ['trigger_field_key' => null, 'operator' => 'equals', 'value' => ''];
        $this->fields[$index]['visibility']['rules'] = $rules;
        $this->fields[$index]['visibility']['logic'] ??= 'all';
    }

    public function removeVisibilityRule(int $index, int $ruleIndex): void
    {
        if (! isset($this->fields[$index]['visibility']['rules'][$ruleIndex])) {
            return;
        }

        unset($this->fields[$index]['visibility']['rules'][$ruleIndex]);
        $this->fields[$index]['visibility']['rules'] = array_values($this->fields[$index]['visibility']['rules']);
    }

    /** The living master (R-31): click an element on the canvas to edit it beside the sheet. */
    public function selectField(int $index): void
    {
        $this->editingFieldIndex = isset($this->fields[$index]) ? $index : null;
        $this->showFieldSettingsModal = false;
    }

    public function deselectField(): void
    {
        $this->editingFieldIndex = null;
    }

    /** Insert a short-text element at this position and select it; its type is changed in place. */
    public function insertFieldAt(int $position): void
    {
        Gate::authorize('canEditForm', $this->team);

        $this->addField('text');
        $new = array_pop($this->fields);
        $position = max(0, min($position, count($this->fields)));
        array_splice($this->fields, $position, 0, [$new]);
        $this->reindexElementImages();
        $this->editingFieldIndex = $position;
    }

    /** Keeps pending element images attached to the right index across splices. */
    private function reindexElementImages(): void
    {
        // Pending uploads are keyed by index; after an insert the safest honest move is to
        // keep only uploads whose index still points at an image element.
        foreach ($this->elementImages as $index => $upload) {
            if (($this->fields[$index]['type'] ?? null) !== 'image') {
                unset($this->elementImages[$index]);
            }
        }
    }

    /** A copy of the field, directly under it, with its own key (R-30 Phase 2). */
    public function duplicateField(int $index): void
    {
        Gate::authorize('canEditForm', $this->team);

        if (! isset($this->fields[$index])) {
            return;
        }

        $copy = $this->fields[$index];
        $copy['id'] = null;
        $copy['key'] = (string) Str::uuid();
        $copy['label'] = trim(($copy['label'] ?? '')).' (copy)';

        array_splice($this->fields, $index + 1, 0, [$copy]);
    }

    public function removeField(int $index): void
    {
        Gate::authorize('canEditForm', $this->team);

        unset($this->fields[$index]);
        $this->fields = array_values($this->fields);

        // The properties panel must never silently show a different element
        // than the one the creator had open (R-31 Phase 4).
        if ($this->editingFieldIndex === $index) {
            $this->editingFieldIndex = null;
        } elseif ($this->editingFieldIndex !== null && $this->editingFieldIndex > $index) {
            $this->editingFieldIndex--;
        }
    }

    public function moveFieldUp(int $index): void
    {
        if ($index < 1) {
            return;
        }

        [$this->fields[$index - 1], $this->fields[$index]] = [$this->fields[$index], $this->fields[$index - 1]];
        $this->fields = array_values($this->fields);

        // Selection follows the element it was on, whichever of the two moved.
        if ($this->editingFieldIndex === $index) {
            $this->editingFieldIndex = $index - 1;
        } elseif ($this->editingFieldIndex === $index - 1) {
            $this->editingFieldIndex = $index;
        }
    }

    public function moveFieldDown(int $index): void
    {
        if ($index >= count($this->fields) - 1) {
            return;
        }

        [$this->fields[$index + 1], $this->fields[$index]] = [$this->fields[$index], $this->fields[$index + 1]];
        $this->fields = array_values($this->fields);

        if ($this->editingFieldIndex === $index) {
            $this->editingFieldIndex = $index + 1;
        } elseif ($this->editingFieldIndex === $index + 1) {
            $this->editingFieldIndex = $index;
        }
    }

    /**
     * @param  array<int, string>  $orderedKeys
     */
    public function reorderFields(array $orderedKeys): void
    {
        $lookup = [];

        foreach ($this->fields as $field) {
            $lookup[$field['key']] = $field;
        }

        $reordered = [];

        foreach ($orderedKeys as $key) {
            if (isset($lookup[$key])) {
                $reordered[] = $lookup[$key];
                unset($lookup[$key]);
            }
        }

        foreach ($lookup as $remaining) {
            $reordered[] = $remaining;
        }

        $this->fields = $reordered;
    }

    public function openFieldSettings(int $index): void
    {
        $this->editingFieldIndex = $index;
        $this->showFieldSettingsModal = true;
    }

    public function closeFieldSettings(): void
    {
        $this->showFieldSettingsModal = false;
        $this->editingFieldIndex = null;
    }

    /**
     * Save keeps the publish state (R-31): before this, saving a LIVE form silently
     * took it offline. Only Publish/Unpublish changes visibility now.
     */
    public function saveDraft(): void
    {
        $this->persist();

        if ($this->form->is_published) {
            session()->flash('status', 'Saved. The form stays in use.');

            return;
        }

        $this->form->update([
            'is_published' => false,
            'published_at' => null,
            'archived_at' => null,
        ]);

        session()->flash('status', 'Draft saved.');
    }

    public function unpublish(): void
    {
        $this->persist();

        $this->form->update([
            'is_published' => false,
            'published_at' => null,
        ]);

        session()->flash('status', 'Taken out of use — the public link no longer serves this form.');
    }

    public function publish(): void
    {
        $this->persist();

        $this->form->update([
            'is_published' => true,
            'published_at' => now(),
            'archived_at' => null,
        ]);

        session()->flash('status', 'Form published.');
    }

    /**
     * EA-1 (P-03): the 30-second autosave writes only when something changed. Before,
     * every tick rewrote every field and added a version (and, with F-01, detached
     * every answer).
     */
    public function autoSave(): void
    {
        if ($this->savedFingerprint !== '' && hash_equals($this->savedFingerprint, $this->fingerprint())
            && ! $this->logoUpload && ! $this->coverUpload && $this->elementImages === []) {
            return;
        }

        $this->persist(false);
    }

    /** What the master looks like in the editor right now, for the autosave's change check. */
    protected function fingerprint(): string
    {
        return hash('sha256', (string) json_encode([$this->title, $this->description, $this->settings, $this->fields]));
    }

    /** The whole master, saved as one of the organisation's own templates (R-30 Phase 3). */
    public string $templateName = '';

    public function saveAsTemplate(FormTemplateService $templates): void
    {
        Gate::authorize('canEditForm', $this->team);

        $this->validate(['templateName' => ['required', 'string', 'max:160']]);

        $this->persist();

        FormTemplate::query()->create([
            'team_id' => $this->team->id,
            'name' => $this->templateName,
            'description' => $this->description ?: null,
            'payload' => $templates->payloadFromForm($this->form->fresh('fields')),
            'created_by' => (int) Auth::id(),
        ]);

        $this->templateName = '';
        session()->flash('status', 'Saved as a team template — find it under Master templates.');
    }

    public function assignMemberRole(): void
    {
        $user = Auth::user();

        // EA-1 (S-03): only an approver may hand out form roles, only to members of the
        // company, never to themselves, and only the team owner or the form's creator
        // may make someone a form owner (an owner can approve integrations).
        abort_unless($user !== null && $this->form->canManageRolesBy($user), 403);

        $this->validate([
            'selectedMemberId' => ['required', 'integer'],
            'selectedMemberRole' => ['required', 'in:viewer,editor,owner'],
        ]);

        if ((int) $this->selectedMemberId === (int) $user->id) {
            $this->addError('selectedMemberId', 'You cannot change your own role on this form.');

            return;
        }

        if (! $this->form->availableCollaborators()->contains('id', (int) $this->selectedMemberId)) {
            $this->addError('selectedMemberId', 'Only members of this company can be given a role on the form.');

            return;
        }

        if ($this->selectedMemberRole === 'owner'
            && ! ($user->ownsTeam($this->team) || (int) $this->form->user_id === (int) $user->id)) {
            $this->addError('selectedMemberRole', 'Only the company owner or the form\'s creator can make someone a form owner.');

            return;
        }

        FormUserRole::query()->updateOrCreate(
            [
                'form_id' => $this->form->id,
                'user_id' => $this->selectedMemberId,
            ],
            [
                'role' => $this->selectedMemberRole,
            ]
        );

        $this->form->refresh();
        $this->hydrateState();
        session()->flash('status', 'Form role updated.');
    }

    public function removeMemberRole(int $userId): void
    {
        $user = Auth::user();

        abort_unless($user !== null && $this->form->canManageRolesBy($user), 403);

        // A form owner's role can only be lifted by the company owner or the form's creator.
        $role = $this->form->userRoles()->where('user_id', $userId)->value('role');
        if ($role === 'owner' && ! ($user->ownsTeam($this->team) || (int) $this->form->user_id === (int) $user->id)) {
            abort(403);
        }

        $this->form->userRoles()->where('user_id', $userId)->delete();
        $this->form->refresh();
        $this->hydrateState();
        session()->flash('status', 'Form role removed.');
    }

    public function revertToVersion(int $versionId): void
    {
        $version = $this->form->versions()->findOrFail($versionId);

        PublicFormCache::deferring(fn () => DB::transaction(function () use ($version): void {
            $this->form->update([
                'title' => $version->title,
                'description' => $version->description,
                'settings' => $version->settings,
                'current_version' => $version->version_number,
            ]);

            // EA-1 (F-01): a revert also writes in place, so fields that still exist keep
            // their ids (and their answers); fields the version lacks are removed.
            $fieldWriter = new FieldWriter($this->form);

            foreach (($version->fields_snapshot ?? []) as $index => $field) {
                $options = is_array($field['options'] ?? null) ? $field['options'] : [];
                $key = (string) ($options['field_key'] ?? Str::uuid());
                $options['field_key'] = $key;

                $fieldWriter->write($key, isset($field['id']) ? (int) $field['id'] : null, [
                    'type' => (string) ($field['type'] ?? 'text'),
                    'label' => (string) ($field['label'] ?? 'Untitled Field'),
                    'placeholder' => $field['placeholder'] ?? null,
                    'options' => $options,
                    'validation_rules' => $field['validation_rules'] ?? [],
                    'order' => $index + 1,
                ]);
            }

            $fieldWriter->removeUnwritten();

            $this->form->refresh();
        }));

        $this->hydrateState();
        $this->savedFingerprint = $this->fingerprint();
        session()->flash('status', 'Form reverted to version #'.$version->version_number.'.');
    }

    public function suggestValidationRules(): void
    {
        foreach ($this->fields as $index => $field) {
            $label = Str::lower((string) ($field['label'] ?? ''));
            $type = (string) ($field['type'] ?? 'text');

            if (str_contains($label, 'email') && $type !== 'email') {
                $this->fields[$index]['type'] = 'email';
            }

            if (str_contains($label, 'phone') && $type === 'number') {
                $this->fields[$index]['type'] = 'text';
            }

            if (str_contains($label, 'name') || str_contains($label, 'email')) {
                $this->fields[$index]['required'] = true;
            }
        }

        session()->flash('status', 'AI suggested validation updates applied.');
    }

    public function suggestConditionalLogicForEditingField(): void
    {
        if ($this->editingFieldIndex === null) {
            return;
        }

        $index = $this->editingFieldIndex;
        $current = $this->fields[$index] ?? null;
        $previous = $index > 0 ? ($this->fields[$index - 1] ?? null) : null;

        if (! is_array($current)) {
            return;
        }

        $this->fields[$index]['conditional_logic'] = app(AiFieldSuggestionEngine::class)
            ->suggestConditionalLogic($current, $previous);
    }

    protected function persist(bool $flashOnError = true): void
    {
        $user = Auth::user();

        if (! $user || (! Gate::forUser($user)->allows('canEditForm', $this->team) && ! $this->form->editableBy($user))) {
            abort(403);
        }

        $validated = $this->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'settings.confirmation_message' => ['nullable', 'string', 'max:1000'],
            'settings.limit_responses' => ['nullable', 'integer', 'min:1'],
            'settings.open_at' => ['nullable', 'date'],
            'settings.close_at' => ['nullable', 'date', 'after_or_equal:settings.open_at'],
            'settings.webhook_url' => ['nullable', 'url', 'max:2048', new SafeWebhookUrl],
            'settings.slack_webhook_url' => ['nullable', 'url', 'max:2048', new SafeWebhookUrl],
            'settings.zapier_webhook_url' => ['nullable', 'url', 'max:2048', new SafeWebhookUrl],
            'settings.make_webhook_url' => ['nullable', 'url', 'max:2048', new SafeWebhookUrl],
            'settings.theme' => ['nullable', 'in:light,dark,brand'],
            'settings.theme_preset' => ['nullable', 'in:carbon,midnight,letterhead,plain'],
            'settings.doc_width' => ['nullable', 'in:narrow,standard,wide'],
            'settings.brand_color' => ['nullable', 'regex:/^#?[0-9A-Fa-f]{6}$/'],
            'settings.custom_css' => ['nullable', 'string', 'max:8000'],
            'settings.retention_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'settings.consent_required' => ['boolean'],
            'settings.consent_label' => ['nullable', 'string', 'max:255'],
            'settings.quiz_enabled' => ['boolean'],
            'settings.quiz_answer_key_json' => ['nullable', 'string', 'max:10000'],
            'settings.conversational_mode' => ['boolean'],
            'settings.presentation' => ['nullable', 'in:document,landing'],
            'settings.access_password_new' => ['nullable', 'string', 'min:4', 'max:72'],
            'settings.access_password_remove' => ['boolean'],
            'settings.allow_embed' => ['boolean'],
            'settings.completion_title' => ['nullable', 'string', 'max:120'],
            'settings.completion_show_another' => ['boolean'],
            'settings.completion_redirect_url' => ['nullable', 'url:http,https', 'max:2048'],
            'settings.privacy_url' => ['nullable', 'url:http,https', 'max:2048'],
            'settings.integrations_include_device' => ['boolean'],
            'settings.completion_redirect_label' => ['nullable', 'string', 'max:60'],
            'settings.crm_provider' => ['nullable', 'in:none,hubspot,pipedrive,generic'],
            'settings.crm_webhook_url' => ['nullable', 'url', 'max:2048', new SafeWebhookUrl],
            'logoUpload' => ['nullable', 'image', 'max:5120'],
            'coverUpload' => ['nullable', 'image', 'max:5120'],
            'fields' => ['array'],
            'fields.*.type' => ['required', 'string', 'in:'.implode(',', FieldTypes::ALL)],
            'fields.*.label' => ['required', 'string', 'max:255'],
            'fields.*.placeholder' => ['nullable', 'string', 'max:255'],
            'fields.*.options' => ['nullable', 'string'],
            'fields.*.default_value' => ['nullable', 'string', 'max:1000'],
            'fields.*.body' => ['nullable', 'string', 'max:5000'],
            'fields.*.rows' => ['nullable', 'string', 'max:2000'],
            'fields.*.formula' => ['nullable', 'string', 'max:500'],
            'fields.*.video_url' => ['nullable', 'url', 'max:500'],
            'fields.*.image_path' => ['nullable', 'string', 'max:500'],
            'elementImages.*' => ['nullable', 'image', 'max:5120'],
            'fields.*.required' => ['boolean'],
            'fields.*.helper_text' => ['nullable', 'string', 'max:500'],
            'fields.*.conditional_logic' => ['nullable', 'string', 'max:1000'],
            'fields.*.visibility_rule.trigger_field_key' => ['nullable', 'string'],
            'fields.*.visibility_rule.operator' => ['nullable', 'in:equals,not_equals,contains'],
            'fields.*.visibility_rule.value' => ['nullable', 'string', 'max:255'],
            'fields.*.visibility.logic' => ['nullable', 'in:all,any'],
            'fields.*.visibility.rules' => ['nullable', 'array', 'max:10'],
            'fields.*.visibility.rules.*.trigger_field_key' => ['nullable', 'string'],
            'fields.*.visibility.rules.*.operator' => ['nullable', 'in:'.implode(',', FormFieldVisibilityEvaluator::OPERATORS)],
            'fields.*.visibility.rules.*.value' => ['nullable', 'string', 'max:255'],
        ]);

        $formData = [
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'logo_path' => $this->form->logo_path,
            'settings' => [
                'confirmation_message' => $validated['settings']['confirmation_message'] ?? 'Thanks for your submission.',
                'limit_responses' => $validated['settings']['limit_responses'] ?? null,
                'open_at' => $validated['settings']['open_at'] ?? null,
                'close_at' => $validated['settings']['close_at'] ?? null,
                'theme' => $validated['settings']['theme'] ?? 'light',
                'theme_preset' => $validated['settings']['theme_preset'] ?? 'carbon',
                'doc_width' => $validated['settings']['doc_width'] ?? 'standard',
                'brand_color' => $validated['settings']['brand_color'] ?? '#2b4a9e',
                'custom_css' => $this->sanitizeCustomCss((string) ($validated['settings']['custom_css'] ?? '')),
                'retention_days' => $validated['settings']['retention_days'] ?? null,
                'consent_required' => (bool) ($validated['settings']['consent_required'] ?? false),
                'consent_label' => $validated['settings']['consent_label'] ?? 'I consent to processing my submitted data.',
                'quiz_enabled' => (bool) ($validated['settings']['quiz_enabled'] ?? false),
                'quiz_answer_key' => $this->parseAnswerKey((string) ($validated['settings']['quiz_answer_key_json'] ?? '')),
                'conversational_mode' => (bool) ($validated['settings']['conversational_mode'] ?? false),
                'presentation' => $validated['settings']['presentation'] ?? 'document',
                'completion_title' => $validated['settings']['completion_title'] ?? null,
                'completion_show_another' => (bool) ($validated['settings']['completion_show_another'] ?? false),
                'completion_redirect_url' => $validated['settings']['completion_redirect_url'] ?? null,
                'privacy_url' => $validated['settings']['privacy_url'] ?? null,
                'integrations_include_device' => (bool) ($validated['settings']['integrations_include_device'] ?? false),
                'completion_redirect_label' => $validated['settings']['completion_redirect_label'] ?? null,
                // Server-set, never a text input: the stored path of the last cover upload
                // (or null after "Remove the cover"). Read from the database, not from the
                // client-writable editor state (EA-2, S-11).
                'cover_path' => $this->coverRemoved ? null : data_get($this->form->getOriginal('settings'), 'cover_path'),
                // Publishing controls (R-30 leftovers). Only the HASH is ever stored;
                // a new password replaces it, "remove" clears it, silence keeps it.
                'access_password_hash' => ($validated['settings']['access_password_remove'] ?? false)
                    ? null
                    : (filled($validated['settings']['access_password_new'] ?? null)
                        ? Hash::make($validated['settings']['access_password_new'])
                        : data_get($this->form->settings, 'access_password_hash')),
                'allow_embed' => (bool) ($validated['settings']['allow_embed'] ?? false),
                'crm_provider' => $validated['settings']['crm_provider'] ?? 'none',
            ],
        ];

        if ($this->logoUpload) {
            $formData['logo_path'] = $this->logoUpload->store('form-logos', config('dotforms.forms.upload_disk', 'public'));
        }

        if ($this->coverUpload) {
            $formData['settings']['cover_path'] = $this->coverUpload->store('form-covers', config('dotforms.forms.upload_disk', 'public'));
        }

        // One atomic write: a visitor (or a failure) must never see or leave
        // a half-saved form. Cache invalidation is held back and applied once
        // after the commit instead of once per saved field.
        PublicFormCache::deferring(fn () => DB::transaction(function () use ($formData, $validated): void {
            $this->form->fill($formData);
            $this->form->save();

            $this->syncIntegrations($validated['settings']);

            // EA-1 (F-01): fields are updated IN PLACE, matched by their stable builder key,
            // so a field keeps its database id for life. Answers are stored by field id, so
            // the old delete-and-recreate detached every earlier answer on each save.
            $fieldWriter = new FieldWriter($this->form);
            $storedFields = $this->form->fields()->get();
            $storedImagePaths = $storedFields
                ->mapWithKeys(fn ($f) => [(string) ($f->options['field_key'] ?? 'id-'.$f->id) => $f->options['image_path'] ?? null])
                ->all();

            foreach ($validated['fields'] as $index => $field) {
                $options = [];

                if (FieldTypes::usesChoices($field['type'])) {
                    $options = collect(explode(',', (string) ($field['options'] ?? '')))
                        ->map(fn (string $option) => trim($option))
                        ->filter()
                        ->values()
                        ->all();
                }

                $rules = [];
                if (! empty($field['required']) && FieldTypes::collectsAnswer($field['type'])) {
                    $rules[] = 'required';
                }
                $rules = array_merge($rules, FieldTypes::storedRules($field['type']));

                // Content elements (R-31): a video must parse to a known provider, and an
                // image element stores its upload beside the form's other media.
                $video = null;
                if ($field['type'] === 'video' && filled($field['video_url'] ?? null)) {
                    $video = VideoEmbed::parse((string) $field['video_url']);

                    if ($video === null) {
                        throw ValidationException::withMessages([
                            'fields.'.$index.'.video_url' => 'Only YouTube and Vimeo links can be embedded.',
                        ]);
                    }
                }

                // Only the path the server stored for this element, never one the client
                // typed (EA-2, S-11): a new upload replaces it.
                $imagePath = $storedImagePaths[(string) ($this->fields[$index]['key'] ?? '')]
                    ?? $storedImagePaths['id-'.(int) ($this->fields[$index]['id'] ?? 0)]
                    ?? null;
                // A duplicated element carries its source's picture: accepted only when it
                // is a path this form already stored.
                if ($imagePath === null && in_array($field['image_path'] ?? null, array_filter($storedImagePaths), true)) {
                    $imagePath = $field['image_path'];
                }
                if ($field['type'] === 'image' && isset($this->elementImages[$index])) {
                    $imagePath = $this->elementImages[$index]->store(
                        'form-media/'.$this->form->id,
                        config('dotforms.forms.upload_disk', 'public')
                    );
                }
                if ($field['type'] !== 'image') {
                    $imagePath = null;
                }

                // The stable builder-assigned UUID: what visibility rules reference, and
                // what matches this row to its database field on save (EA-1).
                $key = (string) ($this->fields[$index]['key'] ?? Str::uuid());

                // Logic v2: keep only complete rules; the legacy single-rule block
                // mirrors the first one so older readers (and snapshots) stay valid.
                $v2 = $field['visibility'] ?? null;
                $v2Rules = [];
                foreach ((array) ($v2['rules'] ?? []) as $candidate) {
                    if (is_array($candidate) && ! empty($candidate['trigger_field_key'])) {
                        $v2Rules[] = [
                            'trigger_field_key' => (string) $candidate['trigger_field_key'],
                            'operator' => (string) ($candidate['operator'] ?? 'equals'),
                            'value' => (string) ($candidate['value'] ?? ''),
                        ];
                    }
                }

                $rule = $field['visibility_rule'] ?? null;
                $triggerKey = is_array($rule) ? ($rule['trigger_field_key'] ?? null) : null;

                if ($v2Rules !== [] && $triggerKey === null) {
                    $triggerKey = $v2Rules[0]['trigger_field_key'];
                    $rule = $v2Rules[0];
                } elseif ($v2Rules === [] && $triggerKey) {
                    // A rule set only through the legacy control still lands in v2.
                    $v2Rules = [[
                        'trigger_field_key' => (string) $triggerKey,
                        'operator' => (string) ($rule['operator'] ?? 'equals'),
                        'value' => (string) ($rule['value'] ?? ''),
                    ]];
                }

                $fieldWriter->write($key, $this->fields[$index]['id'] ?? null, [
                    'type' => $field['type'],
                    'label' => $field['label'],
                    'placeholder' => $field['placeholder'] ?: null,
                    'options' => [
                        'choices' => $options,
                        'default_value' => $field['type'] === 'hidden' ? ($field['default_value'] ?? null) : null,
                        'body' => $field['type'] === 'text_block' ? ($field['body'] ?? null) : null,
                        'rows' => $field['type'] === 'matrix'
                            ? collect(explode(',', (string) ($field['rows'] ?? '')))->map(fn ($r) => trim($r))->filter()->values()->all()
                            : null,
                        'formula' => $field['type'] === 'calculated' ? ($field['formula'] ?? null) : null,
                        'video_url' => $field['type'] === 'video' ? ($field['video_url'] ?? null) : null,
                        'video' => $video,
                        'image_path' => $imagePath,
                        'helper_text' => $field['helper_text'] ?? null,
                        'conditional_logic' => $field['conditional_logic'] ?? null,
                        'field_key' => $key,
                        'visibility_rule' => $triggerKey ? [
                            'trigger_field_key' => $triggerKey,
                            'operator' => $rule['operator'] ?? 'equals',
                            'value' => $rule['value'] ?? '',
                        ] : null,
                        'visibility' => $v2Rules !== [] ? [
                            'logic' => (($v2['logic'] ?? 'all') === 'any') ? 'any' : 'all',
                            'rules' => $v2Rules,
                        ] : null,
                    ],
                    'validation_rules' => $rules,
                    'order' => $index + 1,
                ]);
            }

            $fieldWriter->removeUnwritten();

            $this->form->refresh();
            $this->createVersionSnapshot();
        }));
        $this->hydrateState();
        $this->savedFingerprint = $this->fingerprint();
        $this->logoUpload = null;
        $this->coverUpload = null;
        $this->coverRemoved = false;
        $this->elementImages = [];
        $this->lastSavedAt = now()->format('H:i');

        // ->toOthers(): the saving client already has what it just wrote;
        // this only needs to reach other tabs with this form's builder
        // open, so they know to reload rather than have their own next
        // autosave silently clobber it.
        broadcast(new FormBuilderUpdated($this->form->id, (int) $user->id, (string) $user->name))->toOthers();

        if ($flashOnError) {
            session()->flash('status', 'Changes saved.');
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    protected function syncIntegrations(array $settings): void
    {
        $slots = [
            'webhook_url' => 'webhook',
            'slack_webhook_url' => 'slack',
            'zapier_webhook_url' => 'zapier',
            'make_webhook_url' => 'make',
            'crm_webhook_url' => 'crm',
        ];

        foreach ($slots as $settingsKey => $type) {
            $url = trim((string) ($settings[$settingsKey] ?? ''));
            $existing = $this->form->integrations()->where('type', $type)->first();

            if ($url === '') {
                $existing?->delete();

                continue;
            }

            if ($existing && $existing->url === $url && $existing->status === 'active') {
                // Unchanged active URL -- no-op, does not re-trigger review.
                continue;
            }

            if ($existing) {
                $existing->update([
                    'url' => $url,
                    'status' => 'pending_approval',
                    'rejected_reason' => null,
                    'reviewed_by' => null,
                    'reviewed_at' => null,
                ]);
            } else {
                FormIntegration::create([
                    'form_id' => $this->form->id,
                    'type' => $type,
                    'url' => $url,
                    'status' => 'pending_approval',
                    'proposed_by' => auth()->id(),
                ]);
            }
        }
    }

    protected function hydrateState(): void
    {
        $this->title = $this->form->title;
        $this->description = $this->form->description;
        $this->settings = array_merge([
            'confirmation_message' => 'Thanks for your submission.',
            'limit_responses' => null,
            'open_at' => null,
            'close_at' => null,
            'webhook_url' => null,
            'slack_webhook_url' => null,
            'zapier_webhook_url' => null,
            'make_webhook_url' => null,
            'theme' => 'light',
            'theme_preset' => null,
            'doc_width' => 'standard',
            'brand_color' => '#2b4a9e',
            'custom_css' => null,
            'retention_days' => null,
            'consent_required' => false,
            'consent_label' => 'I consent to processing my submitted data.',
            'quiz_enabled' => false,
            'quiz_answer_key' => [],
            'conversational_mode' => false,
            'presentation' => 'document',
            'completion_title' => null,
            'completion_show_another' => false,
            'completion_redirect_url' => null,
            'completion_redirect_label' => null,
            'privacy_url' => null,
            'integrations_include_device' => false,
            'cover_path' => null,
            'access_password_hash' => null,
            'access_password_new' => null,
            'access_password_remove' => false,
            'allow_embed' => false,
            'crm_provider' => 'none',
            'crm_webhook_url' => null,
        ], $this->form->settings ?? []);

        // A master saved before the theme studio maps its legacy theme onto a preset,
        // so the builder shows what the public document already renders.
        $this->settings['theme_preset'] ??= ['light' => 'carbon', 'dark' => 'midnight', 'brand' => 'letterhead'][$this->settings['theme'] ?? 'light'] ?? 'carbon';

        foreach ($this->form->integrations as $integration) {
            $key = match ($integration->type) {
                'webhook' => 'webhook_url',
                'slack' => 'slack_webhook_url',
                'zapier' => 'zapier_webhook_url',
                'make' => 'make_webhook_url',
                'crm' => 'crm_webhook_url',
                default => null,
            };

            if ($key !== null) {
                $this->settings[$key] = $integration->url;
            }
        }

        $this->settings['quiz_answer_key_json'] = json_encode($this->settings['quiz_answer_key'] ?? [], JSON_PRETTY_PRINT);

        $this->formRoles = $this->form
            ->userRoles()
            ->with('user')
            ->get()
            ->map(fn (FormUserRole $role) => [
                'user_id' => $role->user_id,
                'user_name' => $role->user?->name,
                'role' => $role->role,
            ])
            ->values()
            ->all();

        $this->versions = $this->form
            ->versions()
            ->latest('version_number')
            ->take(10)
            ->get(['id', 'version_number', 'created_at'])
            ->map(fn (FormVersion $version) => [
                'id' => $version->id,
                'version_number' => $version->version_number,
                'created_at' => optional($version->created_at)?->toDateTimeString(),
            ])
            ->all();

        $this->fields = $this->form->fields()
            ->orderBy('order')
            ->get()
            ->map(function ($field): array {
                $choices = $field->options['choices'] ?? [];
                $rule = $field->options['visibility_rule'] ?? null;

                return [
                    'id' => $field->id,
                    // Falls back to a fresh key only for fields saved
                    // before this feature existed -- every field saved
                    // from here on always has one (see persist()).
                    'key' => (string) ($field->options['field_key'] ?? Str::uuid()),
                    'type' => $field->type,
                    'label' => $field->label,
                    'placeholder' => $field->placeholder,
                    'options' => is_array($choices) ? implode(', ', $choices) : '',
                    'default_value' => $field->options['default_value'] ?? null,
                    'body' => $field->options['body'] ?? null,
                    'video_url' => $field->options['video_url'] ?? null,
                    'image_path' => $field->options['image_path'] ?? null,
                    'rows' => is_array($field->options['rows'] ?? null) ? implode(', ', $field->options['rows']) : '',
                    'formula' => $field->options['formula'] ?? null,
                    'required' => in_array('required', $field->validation_rules ?? [], true),
                    'helper_text' => $field->options['helper_text'] ?? null,
                    'conditional_logic' => $field->options['conditional_logic'] ?? null,
                    'visibility_rule' => [
                        'trigger_field_key' => is_array($rule) ? ($rule['trigger_field_key'] ?? null) : null,
                        'operator' => is_array($rule) ? ($rule['operator'] ?? 'equals') : 'equals',
                        'value' => is_array($rule) ? ($rule['value'] ?? '') : '',
                    ],
                    'visibility' => (function () use ($field, $rule): array {
                        $stored = $field->options['visibility'] ?? null;

                        if (is_array($stored) && ! empty($stored['rules'])) {
                            return [
                                'logic' => (($stored['logic'] ?? 'all') === 'any') ? 'any' : 'all',
                                'rules' => array_values($stored['rules']),
                            ];
                        }

                        if (is_array($rule) && ! empty($rule['trigger_field_key'])) {
                            return ['logic' => 'all', 'rules' => [[
                                'trigger_field_key' => $rule['trigger_field_key'],
                                'operator' => $rule['operator'] ?? 'equals',
                                'value' => $rule['value'] ?? '',
                            ]]];
                        }

                        return ['logic' => 'all', 'rules' => []];
                    })(),
                ];
            })
            ->toArray();
    }

    public function getIntegrationsProperty(): Collection
    {
        return $this->form->integrations()->get()->keyBy('type');
    }

    /** EA-4 (E-08): delivered and failed pushes per integration over the last week. */
    public function getDeliveryCountsProperty(): array
    {
        $counts = [];

        FormDelivery::query()
            ->where('form_id', $this->form->id)
            ->where('created_at', '>=', now()->subDays(7))
            ->selectRaw('integration_type, status, COUNT(*) as n')
            ->groupBy('integration_type', 'status')
            ->get()
            ->each(function ($row) use (&$counts): void {
                $counts[$row->integration_type][$row->status] = (int) $row->getAttribute('n');
            });

        return $counts;
    }

    public function approveIntegration(string $type): void
    {
        abort_unless($this->form->isApprover(Auth::user()), 403);

        $integration = $this->form->integrations()->where('type', $type)->first();

        if (! $integration || $integration->status !== 'pending_approval') {
            return;
        }

        $integration->update([
            'status' => 'active',
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
        ]);
    }

    public function rejectIntegration(string $type, string $reason): void
    {
        abort_unless($this->form->isApprover(Auth::user()), 403);

        if (trim($reason) === '') {
            throw ValidationException::withMessages([
                'integrationRejectReason' => 'A rejection reason is required.',
            ]);
        }

        $integration = $this->form->integrations()->where('type', $type)->first();

        if (! $integration || $integration->status !== 'pending_approval') {
            return;
        }

        $integration->update([
            'status' => 'rejected',
            'rejected_reason' => $reason,
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
        ]);
    }

    public function promptRejectIntegration(string $type): void
    {
        $this->rejectingIntegrationType = $type;
        $this->integrationRejectReason = '';
    }

    /** Clears the cover on the next save; the file itself is kept until retention cleanup. */
    public function removeCover(): void
    {
        $this->settings['cover_path'] = null;
        $this->coverUpload = null;
        $this->coverRemoved = true;
    }

    public function cancelRejectIntegration(): void
    {
        $this->rejectingIntegrationType = null;
        $this->integrationRejectReason = '';
    }

    public function confirmRejectIntegration(): void
    {
        if (! $this->rejectingIntegrationType) {
            return;
        }

        $this->rejectIntegration($this->rejectingIntegrationType, $this->integrationRejectReason);
        $this->rejectingIntegrationType = null;
        $this->integrationRejectReason = '';
    }

    /** The public link's QR, drawn server-side as SVG (R-30 share controls). */
    protected function qrSvg(string $url): string
    {
        $writer = new Writer(
            new ImageRenderer(
                new RendererStyle(168, 0),
                new SvgImageBackEnd
            )
        );

        return trim(preg_replace('/^<\?xml[^>]*\?>\s*/', '', $writer->writeString($url)) ?? '');
    }

    public function render()
    {
        $publicUrl = route('forms.public', ['slug' => $this->form->slug]);

        return view('livewire.forms.builder', [
            'publicUrl' => $publicUrl,
            'qrSvg' => $this->qrSvg($publicUrl),
            'previewUrl' => route('forms.public', ['slug' => $this->form->slug]).'?preview=1',
            'submissionsUrl' => route('teams.forms.submissions', ['team' => $this->team, 'form' => $this->form]),
            'aiSuggestionsUrl' => route('teams.forms.ai-suggestions', ['team' => $this->team, 'form' => $this->form]),
            'aiAnalyticsUrl' => route('teams.forms.ai-analytics', ['team' => $this->team, 'form' => $this->form]),
            'logoUrl' => $this->form->logo_path ? asset('storage/'.$this->form->logo_path) : null,
            'coverUrl' => filled($this->settings['cover_path'] ?? null) ? asset('storage/'.$this->settings['cover_path']) : null,
            'collaborators' => $this->form->availableCollaborators(),
        ]);
    }

    protected function sanitizeCustomCss(string $css): string
    {
        $sanitized = preg_replace('/<[^>]*>/', '', $css) ?? '';
        $sanitized = preg_replace('/@import\s+[^;]+;?/i', '', $sanitized) ?? '';
        $sanitized = preg_replace('/expression\s*\([^)]*\)/i', '', $sanitized) ?? '';
        $sanitized = preg_replace('/javascript\s*:/i', '', $sanitized) ?? '';
        // EA-3 (S-25): no outside fetches -- a remote url() or @font-face would hand every
        // respondent's IP address to a third party. Only data: URLs survive.
        $sanitized = preg_replace('/url\s*\(\s*([\'"]?)\s*(?!data:)[^)]*\)/i', 'none', $sanitized) ?? '';
        $sanitized = preg_replace('/@font-face\s*\{[^}]*\}/i', '', $sanitized) ?? '';

        return trim($sanitized);
    }

    protected function parseAnswerKey(string $json): array
    {
        $trimmed = trim($json);

        if ($trimmed === '') {
            return [];
        }

        $decoded = json_decode($trimmed, true);

        return is_array($decoded) ? $decoded : [];
    }

    protected function createVersionSnapshot(): void
    {
        $nextVersion = (int) $this->form->versions()->max('version_number') + 1;

        $fields = $this->form->fields()
            ->orderBy('order')
            ->get(['id', 'type', 'label', 'placeholder', 'options', 'validation_rules', 'order'])
            ->map(fn ($field) => [
                // EA-1: the id is recorded so answers can always be traced to a version.
                'id' => $field->id,
                'type' => $field->type,
                'label' => $field->label,
                'placeholder' => $field->placeholder,
                'options' => $field->options,
                'validation_rules' => $field->validation_rules,
                'order' => $field->order,
            ])
            ->values()
            ->all();

        $this->form->versions()->create([
            'user_id' => Auth::id(),
            'version_number' => $nextVersion,
            'title' => $this->form->title,
            'description' => $this->form->description,
            'settings' => $this->form->settings,
            'fields_snapshot' => $fields,
        ]);

        $this->form->update([
            'current_version' => $nextVersion,
        ]);
    }
}
