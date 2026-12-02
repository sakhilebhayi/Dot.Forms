<?php

namespace App\Services;

use App\Models\Form;

/**
 * Records a numbered snapshot of a form (its settings and fields) each time it is published or reverted. Moved out of the
 * Livewire builder (EA-8, Q-02).
 */
class FormVersionService
{
    public function snapshot(Form $form, ?int $userId): void
    {
        $nextVersion = (int) $form->versions()->max('version_number') + 1;

        $fields = $form->fields()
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

        $form->versions()->create([
            'user_id' => $userId,
            'version_number' => $nextVersion,
            'title' => $form->title,
            'description' => $form->description,
            'settings' => $form->settings,
            'fields_snapshot' => $fields,
        ]);

        $form->update(['current_version' => $nextVersion]);
    }
}
