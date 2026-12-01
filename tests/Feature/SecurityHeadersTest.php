<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Baseline browser protections are on every response, a route's own stricter header is kept, and the enforced nonce policy reports to /csp-report. */
class SecurityHeadersTest extends TestCase
{
    public function test_every_response_carries_the_baseline_headers(): void
    {
        $response = $this->get('/');

        $response->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertSame(
            'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
            $response->headers->get('Permissions-Policy'),
        );
        $this->get('/up')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get('/does-not-exist')->assertNotFound()->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }

    public function test_hsts_is_sent_on_https_only_and_can_be_switched_off(): void
    {
        config(['security.hsts_seconds' => 15552000]);

        $this->assertFalse($this->get('/')->headers->has('Strict-Transport-Security'), 'plain http never gets HSTS');

        $secure = $this->get('https://localhost/');
        $this->assertSame('max-age=15552000', $secure->headers->get('Strict-Transport-Security'), 'max-age only: no includeSubDomains, no preload');

        config(['security.hsts_seconds' => 0]);
        $this->assertFalse($this->get('https://localhost/')->headers->has('Strict-Transport-Security'));
    }

    public function test_a_stricter_header_set_by_the_route_is_not_overwritten(): void
    {
        Route::get('/__strict', fn () => response('x')->header('X-Frame-Options', 'DENY'));

        $this->get('/__strict')->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_the_policy_is_enforced_nonce_based_and_reports_to_the_csp_endpoint(): void
    {
        $response = $this->get('/');

        $policy = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'self'", $policy);
        $this->assertStringContainsString('report-uri /csp-report', $policy);
        $this->assertStringContainsString('report-to csp', $policy);
        $this->assertStringContainsString('csp="', (string) $response->headers->get('Reporting-Endpoints'));
        $this->assertStringContainsString("frame-ancestors 'self'", $policy);
        $this->assertStringContainsString("object-src 'none'", $policy);
        $this->assertStringContainsString("base-uri 'self'", $policy);
        $this->assertFalse($response->headers->has('Content-Security-Policy-Report-Only'), 'enforced, not report-only');
    }

    public function test_the_kill_switch_returns_the_policy_to_report_only(): void
    {
        config(['security.csp_report_only' => true]);

        $response = $this->get('/');

        $this->assertTrue($response->headers->has('Content-Security-Policy-Report-Only'));
        $this->assertFalse($response->headers->has('Content-Security-Policy'));
    }

    public function test_the_nonce_in_the_header_is_the_one_on_the_pages_scripts_and_is_new_each_request(): void
    {
        $first = $this->get('/');
        $second = $this->get('/');

        preg_match("/script-src [^;]*'nonce-([A-Za-z0-9+\/=]+)'/", (string) $first->headers->get('Content-Security-Policy'), $a);
        preg_match("/script-src [^;]*'nonce-([A-Za-z0-9+\/=]+)'/", (string) $second->headers->get('Content-Security-Policy'), $b);

        $this->assertNotEmpty($a[1] ?? null);
        $this->assertNotSame($a[1], $b[1], 'a nonce is never reused');
        $this->assertStringContainsString('nonce="'.$a[1].'"', $first->getContent(), 'the inline script on the landing page carries the nonce');
    }

    public function test_every_inline_script_in_the_views_declares_the_nonce(): void
    {
        $missing = [];

        foreach ((new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views')))) as $file) {
            if (! str_ends_with((string) $file, '.blade.php')) {
                continue;
            }

            // A Livewire @script block is run by Livewire itself (evaluated, not parsed as an element), so it needs no nonce.
            $source = (string) preg_replace('/@script\b.*?@endscript/s', '', (string) file_get_contents((string) $file));

            preg_match_all('/<script\b([^>]*)>/i', $source, $tags);

            foreach ($tags[1] as $attributes) {
                $external = str_contains($attributes, 'src=');
                $data = (bool) preg_match('/type="application\/(json|ld\+json)"/', $attributes);

                if (! $external && ! $data && ! str_contains($attributes, 'nonce=')) {
                    $missing[] = str_replace(base_path().'/', '', (string) $file);
                }
            }
        }

        $this->assertSame([], $missing, 'an inline <script> without the CSP nonce would be blocked');
    }

    public function test_hsts_includes_subdomains_only_when_the_owner_turns_it_on(): void
    {
        config(['security.hsts_seconds' => 15552000, 'security.hsts_include_subdomains' => true]);

        $this->assertSame('max-age=15552000; includeSubDomains', $this->get('https://localhost/')->headers->get('Strict-Transport-Security'));
    }

    public function test_the_policy_allows_the_outside_origins_the_layouts_load(): void
    {
        $policy = (string) $this->get('/')->headers->get('Content-Security-Policy');

        preg_match('/script-src ([^;]+);/', $policy, $script);
        $this->assertStringNotContainsString('jsdelivr', $script[1], 'R-52: Chart.js is bundled with the app, no script host is allowed');
        $this->assertStringNotContainsString("'unsafe-inline'", $script[1], 'EA-5: inline script elements need the nonce');
        $this->assertStringContainsString("'unsafe-eval'", $script[1], 'Alpine evaluates its expressions with the Function constructor');

        $this->assertStringNotContainsString('fonts.googleapis.com', $policy, 'R-52: Roboto is self-hosted');
        $this->assertStringNotContainsString('fonts.gstatic.com', $policy);
        $this->assertStringContainsString("font-src 'self' data:;", $policy);
        $this->assertMatchesRegularExpression('/img-src [^;]*data: blob:[^;]*https:\/\/images\.unsplash\.com/', $policy);
        $this->assertMatchesRegularExpression('/img-src [^;]*https:\/\/ui-avatars\.com/', $policy, "Jetstream's default avatar");
        $this->assertStringContainsString("connect-src 'self' wss: https:", $policy);
    }

    public function test_violation_reports_are_accepted_without_a_session_a_csrf_token_or_a_login(): void
    {
        Log::spy();
        $body = json_encode(['csp-report' => [
            'effective-directive' => 'script-src-elem',
            'blocked-uri' => 'https://evil.example/steal?token=SECRET123',
            'document-uri' => 'https://forms.example/x?code=SECRET456',
        ]]);

        // The framework skips CSRF verification while the environment is "testing"; switch it so the route's exemption is really exercised.
        $this->app['env'] = 'local';

        $first = $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], $body);
        $first->assertNoContent();
        $this->assertSame([], $first->headers->getCookies(), 'a report starts no session and sets no cookie');
        $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], $body)->assertNoContent();   // the same pair is logged once a day

        Log::shouldHaveReceived('info')
            ->withArgs(fn ($message, $context = []) => $message === 'csp.violation' && $context === ['directive' => 'script-src-elem', 'blocked_host' => 'evil.example'])
            ->once();
    }

    public function test_the_report_endpoint_accepts_json_and_both_report_shapes_and_ignores_garbage(): void
    {
        $this->postJson('/csp-report', ['csp-report' => ['effective-directive' => 'img-src', 'blocked-uri' => 'inline']])->assertSuccessful();
        $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/reports+json'], 'not json at all')->assertNoContent();
        $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/reports+json'], json_encode([
            ['type' => 'csp-violation', 'body' => ['effectiveDirective' => 'img-src', 'blockedURL' => 'https://images.example/a.png']],
        ]))->assertNoContent();
    }

    public function test_the_report_endpoint_logs_only_the_directive_and_the_host(): void
    {
        Log::spy();
        $this->postJson('/csp-report', ['csp-report' => [
            'effective-directive' => 'font-src',
            'blocked-uri' => 'https://fonts.other.example/a.woff2?key=SECRET789',
            'script-sample' => 'SECRET-SAMPLE',
        ]])->assertNoContent();

        Log::shouldHaveReceived('info')
            ->withArgs(fn ($message, $context = []) => $message === 'csp.violation' && $context === ['directive' => 'font-src', 'blocked_host' => 'fonts.other.example'])
            ->once();
    }

    public function test_the_report_endpoint_is_throttled(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->postJson('/csp-report', ['csp-report' => ['effective-directive' => 'img-src', 'blocked-uri' => 'inline']])->assertNoContent();
        }

        $this->postJson('/csp-report', ['csp-report' => ['effective-directive' => 'img-src', 'blocked-uri' => 'inline']])->assertStatus(429);
    }
}
