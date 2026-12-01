<?php

namespace App\Support;

use App\Models\Form;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Whether a published form takes answers right now (EA-2, F-02/F-03).
 *
 * Before EA-2 the open date and the response limit were stored but never enforced, and
 * the close date only by a scheduled job that the essential-only cron order pauses. Now
 * every check happens when an answer arrives.
 *
 * Dates are typed in the builder as local wall-clock times; they are read in the
 * business time zone (config dotforms.forms.timezone, South Africa by default).
 */
final class FormAvailability
{
    public const UNPUBLISHED = 'unpublished';

    public const NOT_YET_OPEN = 'not_yet_open';

    public const CLOSED = 'closed';

    public const FULL = 'full';

    public static function state(Form $form, ?CarbonInterface $now = null): ?string
    {
        if (! $form->is_published || $form->archived_at !== null) {
            return self::UNPUBLISHED;
        }

        $now ??= now();
        $settings = is_array($form->settings) ? $form->settings : [];

        $openAt = self::moment($settings['open_at'] ?? null);
        if ($openAt !== null && $openAt->greaterThan($now)) {
            return self::NOT_YET_OPEN;
        }

        $closeAt = self::moment($settings['close_at'] ?? null);
        if ($closeAt !== null && $closeAt->lessThanOrEqualTo($now)) {
            return self::CLOSED;
        }

        $limit = (int) ($settings['limit_responses'] ?? 0);
        if ($limit > 0 && $form->submissions()->count() >= $limit) {
            return self::FULL;
        }

        return null;
    }

    /** A date typed in the builder, read in the business time zone; null when unset or unreadable. */
    public static function moment(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value, (string) config('dotforms.forms.timezone', 'Africa/Johannesburg'));
        } catch (\Throwable) {
            return null;
        }
    }

    public static function message(string $state): string
    {
        return match ($state) {
            self::NOT_YET_OPEN => 'This form is not open for answers yet.',
            self::CLOSED => 'This form has closed and no longer takes answers.',
            self::FULL => 'This form has received all the answers it takes.',
            default => 'This form is not taking answers.',
        };
    }
}
