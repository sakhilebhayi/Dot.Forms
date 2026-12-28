<?php

namespace App\Services;

use App\Models\Form;
use App\Models\FormApprovalStep;
use App\Models\FormField;
use App\Models\FormTemplate;
use App\Models\Team;
use App\Models\User;
use App\Support\FieldTypes;
use App\Support\FormTemplates;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns a template payload into a real draft master, and a master back into a payload
 * (R-30 Phase 3). A payload's fields carry symbolic keys; instantiation mints a fresh
 * uuid per key and remaps every visibility rule onto the new keys, so a template's
 * logic works on the very first open. Only registry types survive the trip.
 */
class FormTemplateService
{
    public function instantiate(array $payload, Team $team, User $user): Form
    {
        $title = (string) ($payload['name'] ?? 'Untitled form');

        return DB::transaction(function () use ($payload, $team, $user, $title): Form {
            $form = Form::query()->create([
                'team_id' => $team->id,
                'user_id' => $user->id,
                'title' => $title,
                'slug' => $this->uniqueSlug($title),
                'description' => (string) ($payload['description'] ?? ''),
                'settings' => is_array($payload['settings'] ?? null) ? $payload['settings'] : [],
                'is_published' => false,
            ]);

            foreach ($this->fieldRows($payload) as $row) {
                $form->fields()->create($row);
            }

            // Approval chains A4: a template's suggested steps, by label only. People never travel in a template, so each
            // step starts blank; the builder asks for them and publishing waits until every step names someone.
            foreach (self::approvalStepLabels($payload) as $i => $label) {
                $form->approvalSteps()->create(['position' => $i + 1, 'label' => $label, 'approver_ids' => []]);
            }

            return $form;
        });
    }

    /**
     * The fields a template payload makes, as FormField attributes, in order: what "Use it" saves and what the template
     * preview (T5) draws, so the two can never differ. Types the registry no longer knows are skipped; each field gets a
     * fresh key, and visibility rules are remapped onto them.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    public function fieldRows(array $payload): array
    {
        $rows = [];

        // First pass mints the real keys; the second can then remap rule references.
        $keyMap = [];
        foreach ((array) ($payload['fields'] ?? []) as $field) {
            if (! empty($field['key'])) {
                $keyMap[(string) $field['key']] = (string) Str::uuid();
            }
        }

        $order = 0;
        foreach ((array) ($payload['fields'] ?? []) as $field) {
            $type = (string) ($field['type'] ?? 'text');

            if (! in_array($type, FieldTypes::ALL, true)) {
                continue; // a payload may be old or hand-edited: skip what the registry no longer knows
            }

            $rules = [];
            if (! empty($field['required']) && FieldTypes::collectsAnswer($type)) {
                $rules[] = 'required';
            }
            $rules = array_merge($rules, FieldTypes::storedRules($type));

            $visibility = null;
            if (is_array($field['visibility'] ?? null) && ! empty($field['visibility']['rules'])) {
                $mapped = [];
                foreach ($field['visibility']['rules'] as $rule) {
                    $trigger = $keyMap[(string) ($rule['trigger_field_key'] ?? '')] ?? null;
                    if ($trigger !== null) {
                        $mapped[] = [
                            'trigger_field_key' => $trigger,
                            'operator' => (string) ($rule['operator'] ?? 'equals'),
                            'value' => (string) ($rule['value'] ?? ''),
                        ];
                    }
                }
                if ($mapped !== []) {
                    $visibility = [
                        'logic' => (($field['visibility']['logic'] ?? 'all') === 'any') ? 'any' : 'all',
                        'rules' => $mapped,
                    ];
                }
            }

            $rows[] = [
                'type' => $type,
                'label' => (string) ($field['label'] ?? FieldTypes::label($type)),
                'placeholder' => $field['placeholder'] ?? null,
                'options' => [
                    'choices' => array_values(array_map('strval', (array) ($field['choices'] ?? []))),
                    'default_value' => $type === 'hidden' ? ($field['default_value'] ?? null) : null,
                    'helper_text' => $field['helper'] ?? null,
                    // Everything else a field carries (matrix rows, a formula, a text block's body, video and image
                    // settings...) travels in `extra` and is restored as it was.
                    ...(is_array($field['extra'] ?? null) ? $field['extra'] : []),
                    'conditional_logic' => null,
                    'field_key' => $keyMap[(string) ($field['key'] ?? '')] ?? (string) Str::uuid(),
                    'visibility_rule' => $visibility['rules'][0] ?? null,
                    'visibility' => $visibility,
                ],
                'validation_rules' => $rules,
                'order' => ++$order,
            ];
        }

        return $rows;
    }

    /**
     * The company's own copy of an official template (T5): the payload as it is, marked with the template and version it
     * came from. Pressing twice gives the same copy, not a second one. Null for a template that is not published.
     */
    public function companyCopy(string $slug, Team $team, User $user): ?FormTemplate
    {
        $official = FormTemplates::find($slug);
        if ($official === null) {
            return null;
        }

        $version = (string) ($official['standard']['version'] ?? '');
        $existing = FormTemplate::query()->where('team_id', $team->id)->get()->first(fn (FormTemplate $template) => ($template->payload['based_on']['slug'] ?? null) === $slug
            && ($template->payload['based_on']['version'] ?? null) === $version);

        if ($existing !== null) {
            return $existing;
        }

        $payload = $official;
        unset($payload['standard'], $payload['group']);
        // Where it applies and its notice travel with the copy, so the company's version still says them.
        $payload['based_on'] = ['slug' => $slug, 'name' => $official['name'], 'version' => $version,
            'jurisdiction' => $official['standard']['jurisdiction'] ?? null, 'notice' => $official['standard']['notice'] ?? null];

        return FormTemplate::query()->create([
            'team_id' => $team->id,
            'name' => $official['name'],
            'description' => $official['description'] ?? null,
            'payload' => $payload,
            'created_by' => $user->id,
        ]);
    }

    /**
     * The step labels a payload suggests: plain strings (or arrays with a label, whose other keys are ignored), trimmed to
     * 60 characters, blanks dropped, at most FormApprovalStep::MAX_STEPS.
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    public static function approvalStepLabels(array $payload): array
    {
        $labels = [];
        foreach ((array) ($payload['approval_steps'] ?? []) as $step) {
            $label = is_array($step) ? ($step['label'] ?? '') : $step;
            $label = is_string($label) ? mb_substr(trim($label), 0, 60) : '';
            if ($label !== '') {
                $labels[] = $label;
            }
        }

        return array_slice($labels, 0, FormApprovalStep::MAX_STEPS);
    }

    /** A master serialised back into a payload, for saving as a team template. */
    public function payloadFromForm(Form $form): array
    {
        return [
            'name' => $form->title,
            'description' => (string) ($form->description ?? ''),
            'settings' => collect($form->settings ?? [])
                ->except([
                    'crm_webhook_url', 'webhook_url', 'slack_webhook_url', 'zapier_webhook_url', 'make_webhook_url', 'cover_path', 'access_password_hash',
                    // Per-form state that must not travel: a past close date, a response limit and a quiz key keyed to the source form's field ids.
                    'open_at', 'close_at', 'limit_responses', 'quiz_answer_key',
                ])
                ->all(),
            // Approval chains A4: the step labels travel, the people never do.
            'approval_steps' => $form->approvalSteps()->pluck('label')->all(),
            'fields' => $form->fields()->orderBy('order')->get()->map(function (FormField $field): array {
                $visibility = $field->options['visibility'] ?? null;

                return array_filter([
                    'key' => $field->options['field_key'] ?? (string) Str::uuid(),
                    'type' => $field->type,
                    'label' => $field->label,
                    'placeholder' => $field->placeholder,
                    'choices' => $field->options['choices'] ?? [],
                    'default_value' => $field->options['default_value'] ?? null,
                    'helper' => $field->options['helper_text'] ?? null,
                    'required' => in_array('required', $field->validation_rules ?? [], true),
                    'visibility' => is_array($visibility) && ! empty($visibility['rules']) ? $visibility : null,
                    'extra' => collect($field->options ?? [])
                        ->except(['choices', 'default_value', 'helper_text', 'conditional_logic', 'field_key', 'visibility_rule', 'visibility'])
                        ->all(),
                ], fn ($value) => $value !== null && $value !== '' && $value !== []);
            })->all(),
        ];
    }

    private function uniqueSlug(string $title): string
    {
        // Room for a number at the end: the column holds 255 characters and MariaDB refuses more.
        $base = mb_substr(Str::slug($title), 0, 240) ?: 'form';
        $slug = $base;
        $n = 1;

        while (Form::withoutTeamScope()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.(++$n);
        }

        return $slug;
    }
}
