<?php

namespace App\Support;

use App\Models\Form;
use App\Models\FormAuditEvent;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps respondents' data only as long as promised (EA-3, D-02, D-05).
 *
 * - A form's "retention days" (set in the builder) deletes its older copies, files and
 *   signatures included.
 * - Device details (IP address and browser) are kept in full for a short time for abuse
 *   handling, then reduced: the IP to its network, the browser dropped.
 *
 * It runs when a form is used (a copy is lodged, the desk opens), at most once an hour per
 * form, so it does not depend on the scheduler (paused by the owner's essential-only cron
 * order), and also from `forms:apply-retention` once scheduled work resumes.
 */
final class Retention
{
    /** @return array{deleted: int, minimised: int} */
    public static function apply(Form $form, bool $throttled = true): array
    {
        if ($throttled && ! Cache::add('retention-swept:'.$form->id, true, 3600)) {
            return ['deleted' => 0, 'minimised' => 0];
        }

        $deleted = 0;
        $days = (int) data_get($form->settings, 'retention_days', 0);

        if ($days > 0) {
            $form->submissions()
                ->where('submitted_at', '<', now()->subDays($days))
                ->chunkById(200, function ($copies) use (&$deleted): void {
                    $copies->each->delete();
                    $deleted += $copies->count();
                });
        }

        $minimised = 0;
        $deviceDays = (int) config('dotforms.forms.device_data_days', 30);
        $form->submissions()
            ->where('submitted_at', '<', now()->subDays($deviceDays))
            ->where(fn ($q) => $q->whereNotNull('user_agent')->orWhere('ip_address', 'not like', '%/%'))
            ->whereNotNull('ip_address')
            ->chunkById(200, function ($copies) use (&$minimised): void {
                foreach ($copies as $copy) {
                    $copy->forceFill(['ip_address' => self::network($copy->ip_address), 'user_agent' => null])->saveQuietly();
                    $minimised++;
                }
            });

        if ($deleted > 0 || $minimised > 0) {
            FormAuditEvent::record((int) $form->team_id, (int) $form->id, 'retention.applied', ['deleted' => $deleted, 'minimised' => $minimised]);
        }

        return ['deleted' => $deleted, 'minimised' => $minimised];
    }

    /** 196.21.4.17 -> 196.21.4.0/24; IPv6 -> its /48. */
    public static function network(?string $ip): ?string
    {
        if ($ip === null || str_contains($ip, '/')) {
            return $ip;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return preg_replace('/\.\d+$/', '.0', $ip).'/24';
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $packed = inet_pton($ip);

            return $packed === false ? null : inet_ntop(substr($packed, 0, 6).str_repeat("\0", 10)).'/48';
        }

        return null;
    }
}
