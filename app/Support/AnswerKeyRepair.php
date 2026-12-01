<?php

namespace App\Support;

use App\Models\Form;
use App\Models\FormSubmission;
use App\Models\FormVersion;
use Illuminate\Support\Collection;

/**
 * Re-attaches answers that the old delete-and-recreate builder save detached (EA-1, F-01).
 *
 * Answers are stored keyed by field id. Before EA-1 every save gave every field a new id,
 * so earlier copies point at ids that no longer exist. The answers themselves are intact.
 *
 * How a copy's old ids are traced back to today's fields:
 * - Each save wrote its fields in one transaction, in order, so they took a CONTIGUOUS
 *   run of ids in the order recorded in that save's version snapshot.
 * - A snapshot taken after EA-1 records each field's id: that mapping is exact.
 * - For older snapshots the run's first id is inferred: the offset that places every old
 *   key on an answer-collecting field of the snapshot. When exactly one offset (in the
 *   closest versions before the copy was lodged) fits, the copy is mapped; otherwise it
 *   is reported as ambiguous and left untouched.
 * - A traced field is matched to today's field by its stable builder key (field_key).
 *   Answers whose field has since been removed keep their old key, untouched.
 *
 * Nothing is written unless apply() is called; plan() is the dry run.
 */
final class AnswerKeyRepair
{
    /** How many versions before the copy was lodged are tried (a page opened before a save). */
    private const VERSIONS_TO_TRY = 6;

    /**
     * @return array{form_id: int, copies: int, orphaned: int, mapped: int, partial: int, ambiguous: int, unmatched: int, plans: array<int, array<string, mixed>>}
     */
    public function plan(Form $form): array
    {
        $current = $form->fields()->get();
        $currentIds = $current->pluck('id')->map(fn ($id) => (int) $id)->all();
        $idByKey = $current->mapWithKeys(fn ($f) => [(string) ($f->options['field_key'] ?? '') => (int) $f->id])
            ->forget('')->all();

        $versions = $form->versions()->orderBy('version_number')->get();

        $report = ['form_id' => (int) $form->id, 'copies' => 0, 'orphaned' => 0, 'mapped' => 0, 'partial' => 0,
            'ambiguous' => 0, 'unmatched' => 0, 'plans' => []];

        $form->submissions()->orderBy('id')->chunkById(500, function (Collection $copies) use (&$report, $currentIds, $idByKey, $versions): void {
            foreach ($copies as $copy) {
                $report['copies']++;
                $data = is_array($copy->data) ? $copy->data : [];

                $orphans = collect(array_keys($data))
                    ->filter(fn ($k) => is_int($k) || ctype_digit((string) $k))
                    ->map(fn ($k) => (int) $k)
                    ->reject(fn (int $k) => in_array($k, $currentIds, true))
                    ->sort()->values()->all();

                if ($orphans === []) {
                    continue;
                }

                $report['orphaned']++;
                $trace = $this->trace($orphans, $copy, $versions);

                if ($trace === null) {
                    $report['ambiguous']++;
                    $report['plans'][] = ['submission_id' => $copy->id, 'status' => 'ambiguous', 'orphan_keys' => $orphans];

                    continue;
                }

                $moves = [];
                $kept = [];
                foreach ($trace as $oldId => $fieldKey) {
                    $newId = $idByKey[$fieldKey] ?? null;

                    if ($newId === null || array_key_exists($newId, $data)) {
                        $kept[] = $oldId; // the field was removed since, or the slot is already taken

                        continue;
                    }

                    $moves[$oldId] = $newId;
                }

                $status = $moves === [] ? 'unmatched' : ($kept === [] ? 'mapped' : 'partial');
                $report[$status]++;
                $report['plans'][] = ['submission_id' => $copy->id, 'status' => $status, 'moves' => $moves, 'kept' => $kept];
            }
        });

        return $report;
    }

    /** Writes a plan's moves. Returns how many copies were rewritten. */
    public function apply(array $report): int
    {
        $written = 0;

        foreach ($report['plans'] as $plan) {
            if (empty($plan['moves'])) {
                continue;
            }

            $copy = FormSubmission::query()->find($plan['submission_id']);
            if ($copy === null) {
                continue;
            }

            $data = is_array($copy->data) ? $copy->data : [];
            foreach ($plan['moves'] as $oldId => $newId) {
                if (array_key_exists($oldId, $data) && ! array_key_exists($newId, $data)) {
                    $data[$newId] = $data[$oldId];
                    unset($data[$oldId]);
                }
            }

            $copy->forceFill(['data' => $data])->save();
            $written++;
        }

        return $written;
    }

    /**
     * @param  array<int, int>  $orphans  sorted old field ids
     * @param  Collection<int, FormVersion>  $versions
     * @return array<int, string>|null old id => field_key, or null when no single answer fits
     */
    private function trace(array $orphans, FormSubmission $copy, Collection $versions): ?array
    {
        $lodged = $copy->submitted_at ?? $copy->created_at;
        $candidates = $versions
            ->filter(fn ($v) => $lodged === null || $v->created_at === null || $v->created_at->lte($lodged))
            ->reverse()->take(self::VERSIONS_TO_TRY)->values();

        if ($candidates->isEmpty()) {
            $candidates = $versions->take(self::VERSIONS_TO_TRY);
        }

        $fits = [];

        foreach ($candidates as $version) {
            $snapshot = array_values((array) ($version->fields_snapshot ?? []));

            // Exact: the snapshot recorded ids (EA-1 onward).
            $byId = [];
            foreach ($snapshot as $entry) {
                if (isset($entry['id'])) {
                    $byId[(int) $entry['id']] = (string) ($entry['options']['field_key'] ?? '');
                }
            }
            if ($byId !== [] && array_diff($orphans, array_keys($byId)) === []) {
                return array_intersect_key($byId, array_flip($orphans));
            }

            // Inferred: a contiguous run of ids in snapshot order.
            $n = count($snapshot);
            if ($n === 0) {
                continue;
            }
            $low = max(1, max($orphans) - ($n - 1));
            for ($first = $low; $first <= min($orphans); $first++) {
                $map = [];
                foreach ($orphans as $old) {
                    $entry = $snapshot[$old - $first] ?? null;
                    $key = (string) ($entry['options']['field_key'] ?? '');

                    if ($entry === null || $key === '' || ! FieldTypes::collectsAnswer((string) ($entry['type'] ?? ''))) {
                        continue 2;
                    }
                    $map[$old] = $key;
                }
                $fits[json_encode($map)] = $map;
            }

            // The closest version with a fit wins; only a single fit is trusted.
            if ($fits !== []) {
                return count($fits) === 1 ? array_values($fits)[0] : null;
            }
        }

        return null;
    }
}
