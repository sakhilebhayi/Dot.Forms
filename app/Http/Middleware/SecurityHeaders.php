<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline browser protections on every response. A header the route already set is left alone, so a stricter route-level
 * value (for example a download that sets its own X-Frame-Options) always wins.
 *
 * ENFORCED: X-Content-Type-Options, X-Frame-Options, Referrer-Policy, Permissions-Policy, (HTTPS only) Strict-Transport-Security
 * and, since EA-5, the Content-Security-Policy.
 *
 * The CSP is nonce-based (as InfoDot R-19): a per-request nonce is registered with Vite, so @vite tags and Livewire's assets carry
 * it, and the few hand-written inline scripts declare it. 'unsafe-inline' is gone from script-src. 'unsafe-eval' REMAINS as a
 * documented stack requirement: Livewire 3's bundled Alpine evaluates its expressions with the Function constructor. style-src
 * keeps 'unsafe-inline' (style attributes are used throughout and owner-written form CSS is applied as a style element).
 * script-src-attr stays 'unsafe-inline' until the sign-in pages' inline hover and focus handlers move to CSS (EA-7); the
 * element-level script policy is the part that stops injected script elements.
 *
 * SECURITY_CSP_REPORT_ONLY=true in .env is the kill-switch back to report-only without a deploy; violations report to /csp-report
 * either way. The embeddable public form sets its own frame-ancestors (AllowFormEmbedding): that directive is merged into this
 * policy, never allowed to replace it.
 *
 * HSTS is max-age only unless SECURITY_HSTS_SUBDOMAINS=true: this domain has many sibling subdomains that are not all ready for it.
 * SECURITY_HSTS_SECONDS changes the age, and 0 turns the header off (see config/security.php).
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        // Registered before the views render, so every @vite tag, Livewire asset and nonce-marked inline script carries the
        // same per-request value the header announces.
        $nonce = Vite::useCspNonce();

        $response = $next($request);

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
            // The modern reporting channel; report-to in the policy names it, report-uri stays for older browsers.
            'Reporting-Endpoints' => 'csp="'.url('/csp-report').'"',
        ];

        // A route that set only a frame-ancestors policy (the embeddable public form) keeps its framing rule; everything else
        // in the policy still applies to that page.
        $enforcedCsp = (string) $response->headers->get('Content-Security-Policy', '');
        $ancestors = $this->routeFrameAncestors($enforcedCsp);

        // Report-only mode enforces nothing itself, so the route's own enforced rule must stay in force there.
        if ($ancestors !== null && ! config('security.csp_report_only')) {
            $response->headers->remove('Content-Security-Policy');
        }

        $headers[config('security.csp_report_only') ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy'] = $this->policy($nonce, $ancestors);

        $hstsSeconds = (int) config('security.hsts_seconds', 0);

        if ($request->isSecure() && $hstsSeconds > 0) {
            $headers['Strict-Transport-Security'] = 'max-age='.$hstsSeconds.(config('security.hsts_include_subdomains') ? '; includeSubDomains' : '');
        }

        // A route that set an enforced frame-ancestors policy (the embeddable public
        // form, AllowFormEmbedding) owns its framing: adding X-Frame-Options here would
        // only contradict it in browsers that still read the older header.
        if ($ancestors !== null) {
            unset($headers['X-Frame-Options']);
        }

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }

    /** The frame-ancestors sources a route set in a CSP of its own, or null when it set none. */
    private function routeFrameAncestors(string $csp): ?string
    {
        return preg_match('/frame-ancestors\s+([^;]+)/i', $csp, $m) === 1 ? trim($m[1]) : null;
    }

    /**
     * Outside origins in use (R-52: no script, style or font host any more; Chart.js and Roboto are served from this origin): Unsplash (landing and sign-in photographs) and ui-avatars.com, which Jetstream's HasProfilePhoto uses for a user's default avatar.
     */
    private function policy(string $nonce, ?string $frameAncestors): string
    {
        return "default-src 'self'; "
            ."script-src 'self' 'nonce-{$nonce}' 'unsafe-eval'; "
            ."script-src-attr 'unsafe-inline'; "
            ."style-src 'self' 'unsafe-inline'; "
            ."font-src 'self' data:; "
            ."img-src 'self' data: blob: https://images.unsplash.com https://ui-avatars.com; "
            ."media-src 'self' blob:; "
            // Local development talks to Reverb over plaintext ws:; production websockets are wss: only.
            ."connect-src 'self' wss: https:".(app()->isLocal() ? ' ws:' : '').'; '
            ."frame-src 'self'; frame-ancestors ".($frameAncestors ?? "'self'")."; object-src 'none'; base-uri 'self'; "
            ."form-action 'self' https:; "
            .'report-uri /csp-report; report-to csp';
    }
}
