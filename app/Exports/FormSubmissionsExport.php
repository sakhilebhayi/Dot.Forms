<?php

namespace App\Exports;

use App\Models\Form;
use App\Models\FormField;
use App\Models\FormSubmission;
use App\Support\FieldTypes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/**
 * The desk's export (EA-6, P-02): read in chunks, newest copy first, from a snapshot
 * (copies lodged after the export began are not in it, so paging cannot skip or repeat a
 * row). Built by BuildSubmissionsExportJob, never inside a web request.
 */
class FormSubmissionsExport implements FromQuery, WithChunkReading, WithHeadings, WithMapping
{
    private ?int $maxId = null;

    public function __construct(
        protected Form $form,
        protected array $fieldIds,
        protected int $chunk = 500,
    ) {}

    /** Fixes the snapshot: only copies up to the newest one now are exported. */
    public function snapshot(): static
    {
        $this->maxId = (int) FormSubmission::query()->where('form_id', $this->form->id)->max('id');

        return $this;
    }

    /** @return Collection<int, FormField> */
    protected function columns(): Collection
    {
        return $this->form->fields
            ->filter(fn ($field) => FieldTypes::collectsAnswer($field->type))
            ->whereIn('id', $this->fieldIds)
            ->values();
    }

    public function headings(): array
    {
        $labels = $this->columns()->pluck('label')->all();

        return array_map([self::class, 'safeCell'], array_merge(['Submission ID', 'Submitted At', 'Status', 'Held By', 'Decision', 'Decided By', 'Decided At', 'Consent Given At'], $labels));
    }

    /**
     * EA-3 (S-06): a respondent's answer must never become a live spreadsheet formula
     * (=HYPERLINK, =WEBSERVICE...). A leading = + - @ tab or carriage return gets a
     * quote, the OWASP rule for CSV injection.
     */
    public static function safeCell(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }

    /** @return Builder<FormSubmission> */
    public function query(): Builder
    {
        return FormSubmission::query()
            ->where('form_id', $this->form->id)
            ->when($this->maxId !== null, fn ($q) => $q->where('id', '<=', $this->maxId))
            ->with('assignee:id,name', 'decider:id,name')
            ->orderByDesc('id');
    }

    public function chunkSize(): int
    {
        return $this->chunk;
    }

    /** @return array<int, mixed> */
    public function map(mixed $submission): array
    {
        /** @var FormSubmission $submission */
        $row = [
            $submission->id,
            optional($submission->submitted_at)?->toDateTimeString(),
            FormSubmission::STATUS_LABELS[$submission->status] ?? $submission->status,
            $submission->assignee->name ?? '',
            $submission->decision ? strtoupper($submission->decision) : '',
            $submission->decider->name ?? '',
            $submission->decided_at?->toDateTimeString() ?? '',
            $submission->consent_at?->toDateTimeString() ?? '',
        ];

        foreach ($this->columns() as $field) {
            $value = $submission->data[$field->id] ?? null;

            if (is_bool($value)) {
                $value = $value ? 'Yes' : 'No';
            }

            if (is_array($value)) {
                $value = array_is_list($value)
                    ? implode(', ', array_map('strval', $value))
                    : collect($value)->map(fn ($v, $k) => $k.': '.$v)->implode('; ');
            }

            $row[] = self::safeCell((string) ($value ?? ''));
        }

        return $row;
    }

    /** Every row at once: for tests and small forms only; the job streams chunks instead. */
    public function array(): array
    {
        return $this->query()->get()->map(fn ($s) => $this->map($s))->all();
    }
}
