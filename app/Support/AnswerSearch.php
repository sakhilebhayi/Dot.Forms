<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;

/**
 * Text search inside stored answers (EA-3 F-06, EA-6).
 *
 * Every copy keeps a normalised, flat, lower-cased copy of its answers in
 * `form_submissions.search_text`, written in step with the answers (see
 * FormSubmission::booted). A search matches that column: no JSON escapes (so "/" and
 * non-ASCII text are found as typed), no JSON keys, and LIKE wildcards in the term are
 * escaped. A copy whose column is not yet filled (before the backfill has run) is still
 * found the old way, over the stored JSON, so a deploy never hides a copy from the search.
 */
final class AnswerSearch
{
    /** Longest search text kept for one copy. */
    public const MAX_LENGTH = 20000;

    /**
     * The searchable text of a copy's answers: every answer value, flattened, lower-cased,
     * whitespace collapsed. Keys and booleans are not text.
     *
     * @param  array<int|string, mixed>|null  $data
     */
    public static function textFor(?array $data): string
    {
        $parts = [];
        $answers = $data ?? [];
        array_walk_recursive($answers, function (mixed $value) use (&$parts): void {
            if (is_string($value) || is_int($value) || is_float($value)) {
                $parts[] = (string) $value;
            }
        });

        $text = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', implode(' ', $parts))));

        return mb_substr($text, 0, self::MAX_LENGTH);
    }

    /**
     * @template T of Builder|Relation
     *
     * @param  T  $query
     * @return T
     */
    public static function apply(Builder|Relation $query, string $term): Builder|Relation
    {
        $term = mb_strtolower(trim($term));
        if ($term === '') {
            return $query;
        }

        $like = '%'.self::escapeLike((string) preg_replace('/\s+/u', ' ', $term)).'%';
        $legacy = array_unique([$term, mb_strtolower(substr((string) json_encode($term), 1, -1))]);

        return $query->where(function ($q) use ($like, $legacy): void {
            $q->whereRaw("search_text LIKE ? ESCAPE '!'", [$like])
                ->orWhere(function ($old) use ($legacy): void {
                    $old->whereNull('search_text')->where(function ($any) use ($legacy): void {
                        foreach ($legacy as $spelling) {
                            $any->orWhereRaw("LOWER(data) LIKE ? ESCAPE '!'", ['%'.self::escapeLike($spelling).'%']);
                        }
                    });
                });
        });
    }

    /**
     * Fill the column for every copy that has none. One short write per copy, so it holds
     * no long SQLite write lock and can run beside live traffic; safe to re-run.
     *
     * @return int copies filled
     */
    public static function backfill(int $chunk = 200): int
    {
        $filled = 0;

        DB::table('form_submissions')
            ->whereNull('search_text')
            ->select(['id', 'data'])
            ->orderBy('id')
            ->chunkById($chunk, function ($rows) use (&$filled): void {
                foreach ($rows as $row) {
                    $data = json_decode((string) $row->data, true);

                    DB::table('form_submissions')->where('id', $row->id)->whereNull('search_text')->update([
                        'search_text' => self::textFor(is_array($data) ? $data : null),
                    ]);
                    $filled++;
                }
            });

        return $filled;
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
