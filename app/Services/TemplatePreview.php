<?php

namespace App\Services;

use App\Models\FormField;
use App\Support\FieldTypes;

/**
 * The real preview of a template (connected template library T5): the fields "Use it" would make, built by the same
 * FormTemplateService::fieldRows and never saved, each with the plain words for when it is asked, if only sometimes.
 */
class TemplatePreview
{
    private const SAID = [
        'equals' => 'is',
        'not_equals' => 'is not',
        'contains' => 'contains',
        'empty' => 'is left empty',
        'not_empty' => 'is answered',
        'greater_than' => 'is more than',
        'less_than' => 'is less than',
    ];

    public function __construct(private FormTemplateService $templates) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array{field: FormField, number: int|null, page: int|null, when: string|null}>
     */
    public function fields(array $payload): array
    {
        $rows = $this->templates->fieldRows($payload);
        $labels = [];
        foreach ($rows as $row) {
            $labels[(string) $row['options']['field_key']] = (string) $row['label'];
        }

        $shown = [];
        $number = 0;
        $page = 1;
        foreach ($rows as $index => $row) {
            if ($row['type'] === 'hidden') {
                continue; // carried with an answer, never seen by the person filling it in
            }

            $field = new FormField($row);
            $field->id = $index + 1;

            if ($row['type'] === FieldTypes::PAGE_BREAK) {
                $shown[] = ['field' => $field, 'number' => null, 'page' => ++$page, 'when' => null];

                continue; // where the next page of the form starts
            }

            $shown[] = [
                'field' => $field,
                'number' => FieldTypes::isDisplay($row['type']) ? null : ++$number,
                'page' => null,
                'when' => $this->when($row['options']['visibility'] ?? null, $labels),
            ];
        }

        return $shown;
    }

    /**
     * "Asked only when “Leave type” is Sick", or null for a field that is always asked.
     *
     * @param  array<string, string>  $labels
     */
    private function when(mixed $visibility, array $labels): ?string
    {
        if (! is_array($visibility) || ($visibility['rules'] ?? []) === []) {
            return null;
        }

        $parts = [];
        foreach ($visibility['rules'] as $rule) {
            $label = $labels[(string) ($rule['trigger_field_key'] ?? '')] ?? null;
            $said = self::SAID[(string) ($rule['operator'] ?? '')] ?? null;
            if ($label === null || $said === null) {
                continue;
            }
            $value = in_array($rule['operator'], ['empty', 'not_empty'], true) ? '' : ' '.(string) ($rule['value'] ?? '');
            $parts[] = '“'.$label.'” '.$said.$value;
        }

        return $parts === [] ? null : 'Asked only when '.implode(($visibility['logic'] ?? 'all') === 'any' ? ' or ' : ' and ', $parts).'.';
    }
}
