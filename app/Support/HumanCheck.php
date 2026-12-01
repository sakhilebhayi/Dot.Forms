<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;

/**
 * The optional "are you human" check on public forms (EA-2, S-20): Cloudflare Turnstile.
 * Off unless the owner sets both TURNSTILE_SITE_KEY and TURNSTILE_SECRET_KEY; then every
 * public submit must carry a token Cloudflare confirms. If Cloudflare cannot be reached
 * the check fails closed for that attempt (the respondent can retry).
 */
final class HumanCheck
{
    public static function enabled(): bool
    {
        return filled(config('services.turnstile.site_key')) && filled(config('services.turnstile.secret_key'));
    }

    public static function siteKey(): ?string
    {
        return self::enabled() ? (string) config('services.turnstile.site_key') : null;
    }

    public function passes(?string $token, ?string $ip): bool
    {
        if (! self::enabled()) {
            return true;
        }

        if (! is_string($token) || $token === '' || strlen($token) > 2048) {
            return false;
        }

        try {
            $response = Http::asForm()->timeout(5)->withoutRedirecting()
                ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                    'secret' => (string) config('services.turnstile.secret_key'),
                    'response' => $token,
                    'remoteip' => $ip,
                ]);
        } catch (\Throwable) {
            return false;
        }

        return $response->ok() && $response->json('success') === true;
    }
}
