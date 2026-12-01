<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Text search inside stored answers (EA-3; F-06). Answers are JSON, where "/" is stored
 * as "\/" and non-ASCII letters as "\uXXXX", so the term is matched both as typed and as
 * JSON spells it; LIKE wildcards in the term are escaped.
 */
final class AnswerSearch
{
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

        $spellings = array_unique([$term, mb_strtolower(substr((string) json_encode($term), 1, -1))]);

        return $query->where(function ($q) use ($spellings): void {
            foreach ($spellings as $spelling) {
                $q->orWhereRaw("LOWER(data) LIKE ? ESCAPE '!'", ['%'.self::escapeLike($spelling).'%']);
            }
        });
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
