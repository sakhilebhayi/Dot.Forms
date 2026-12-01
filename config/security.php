<?php

return [
    /*
    | Strict-Transport-Security max-age in seconds, sent on HTTPS responses only. 0 turns the header off.
    | includeSubDomains and preload are deliberately not sent by default: the Dot platforms share a parent domain with
    | roughly 27 sibling subdomains that are not all ready for HTTPS-only. SECURITY_HSTS_SUBDOMAINS=true adds
    | includeSubDomains once the owner has confirmed every sibling is ready.
    */
    'hsts_seconds' => (int) env('SECURITY_HSTS_SECONDS', 15552000),   // 180 days
    'hsts_include_subdomains' => (bool) env('SECURITY_HSTS_SUBDOMAINS', false),

    /*
    | Content-Security-Policy is ENFORCED (nonce-based, EA-5). SECURITY_CSP_REPORT_ONLY=true falls back to report-only without a
    | deploy; violations keep logging through /csp-report either way.
    */
    'csp_report_only' => (bool) env('SECURITY_CSP_REPORT_ONLY', false),

    /*
    | Proxies whose X-Forwarded-* headers are believed: comma separated addresses, or "*" for the provider's edge. Read here (not in
    | bootstrap/app.php) so it still works once the configuration is cached.
    */
    'trusted_proxies' => env('TRUSTED_PROXIES'),
];
