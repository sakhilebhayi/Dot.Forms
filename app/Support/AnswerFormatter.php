<?php

namespace App\Support;

/**
 * One stored answer as plain text for the desk and the copy view. Pure: it takes the
 * value itself, never a record id, so nothing a browser sends can make it read another
 * company's copy (EA-1, S-01).
 */
final class AnswerFormatter
{
    public static function format(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        if (is_array($value)) {
            if (array_is_list($value)) {
                return implode(', ', array_map(fn ($item) => is_scalar($item) ? (string) $item : '', $value));
            }

            return collect($value)
                ->map(fn ($item, $key) => $key.': '.(is_scalar($item) ? (string) $item : ''))
                ->implode('; ');
        }

        return is_scalar($value) ? (string) $value : '';
    }
}
