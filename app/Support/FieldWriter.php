<?php

namespace App\Support;

use App\Models\Form;
use App\Models\FormField;
use Illuminate\Support\Collection;

/**
 * Writes a master's fields in place (EA-1, F-01).
 *
 * Answers are stored keyed by the field's database id, so a field must keep its id for
 * as long as it exists. Each written row is matched to its stored field by the stable
 * builder key (`options.field_key`); a field saved before keys existed is matched by
 * its id. Unmatched rows are created; stored fields nobody wrote are removed.
 */
final class FieldWriter
{
    /** @var Collection<int, FormField> */
    private Collection $existing;

    /** @var array<int, true> ids written in this pass */
    private array $written = [];

    public function __construct(private readonly Form $form)
    {
        $this->existing = $form->fields()->get()->keyBy('id');
    }

    /**
     * @param  array<string, mixed>  $attributes  type, label, placeholder, options, validation_rules, order
     */
    public function write(string $key, ?int $legacyId, array $attributes): FormField
    {
        $attributes['options'] = array_merge((array) ($attributes['options'] ?? []), ['field_key' => $key]);

        $field = $this->match($key, $legacyId);

        if ($field !== null) {
            $field->fill($attributes);

            if ($field->isDirty()) {
                $field->save();
            }
        } else {
            $field = $this->form->fields()->create($attributes);
            $this->existing->put($field->id, $field);
        }

        $this->written[$field->id] = true;

        return $field;
    }

    /** Removes the stored fields that were not written in this pass. */
    public function removeUnwritten(): void
    {
        foreach ($this->existing as $id => $field) {
            if (! isset($this->written[$id])) {
                $field->delete();
            }
        }
    }

    private function match(string $key, ?int $legacyId): ?FormField
    {
        foreach ($this->existing as $id => $field) {
            if (! isset($this->written[$id]) && ($field->options['field_key'] ?? null) === $key) {
                return $field;
            }
        }

        // A field stored before builder keys existed carries no key: its id (from the
        // editor state the server itself produced) is the only link to it.
        if ($legacyId !== null && ! isset($this->written[$legacyId])) {
            $field = $this->existing->get($legacyId);

            if ($field !== null && empty($field->options['field_key'])) {
                return $field;
            }
        }

        return null;
    }
}
