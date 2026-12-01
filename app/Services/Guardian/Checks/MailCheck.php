<?php

namespace App\Services\Guardian\Checks;

use App\Services\Guardian\CheckResult;
use App\Services\Guardian\Contracts\GuardianCheck;
use Illuminate\Support\Facades\DB;

/**
 * EA-4 (E-01): whether mail can actually leave. With the `log` or `array` mailer every
 * email "succeeds" into a file and nobody receives it, so production must use a real
 * transport and a real sender; mail jobs that failed in the last day are counted.
 */
class MailCheck implements GuardianCheck
{
    public function key(): string
    {
        return 'mail';
    }

    public function run(): CheckResult
    {
        $mailer = (string) config('mail.default');
        $from = (string) config('mail.from.address');
        $metrics = ['mailer' => $mailer, 'sender_domain' => str_contains($from, '@') ? substr($from, strpos($from, '@') + 1) : null];

        try {
            $metrics['failed_mail_jobs_24h'] = DB::table('failed_jobs')
                ->where('failed_at', '>=', now()->subDay())
                ->where(fn ($q) => $q->where('payload', 'like', '%Notification%')->orWhere('payload', 'like', '%Mail%'))
                ->count();
        } catch (\Throwable) {
            $metrics['failed_mail_jobs_24h'] = null;
        }

        if (in_array($mailer, ['log', 'array'], true) && app()->environment('production')) {
            return CheckResult::critical("Mail goes to the '{$mailer}' mailer: nobody receives it.", $metrics);
        }

        if (! filter_var($from, FILTER_VALIDATE_EMAIL) || str_ends_with($from, '@example.com')) {
            return CheckResult::critical('No real sender address is configured.', $metrics);
        }

        if (($metrics['failed_mail_jobs_24h'] ?? 0) > 0) {
            return CheckResult::warning('Some emails failed in the last day.', $metrics);
        }

        return CheckResult::healthy('Mail transport and sender are set.', $metrics);
    }
}
