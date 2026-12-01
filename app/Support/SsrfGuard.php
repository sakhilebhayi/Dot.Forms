<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\IpUtils;

class SsrfGuard
{
    /**
     * True only if $url is http(s), has a resolvable host, and every IP that
     * hostname resolves to is a public, routable address — no loopback,
     * private (RFC1918), link-local (including the 169.254.169.254 cloud
     * metadata endpoint), or other reserved range. Used both at
     * settings-save time and again immediately before each outbound
     * webhook request, since DNS can change between the two.
     */
    public static function isSafeUrl(string $url): bool
    {
        $parts = parse_url($url);

        if (! $parts || empty($parts['host']) || empty($parts['scheme'])) {
            return false;
        }

        if (! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return false;
        }

        $host = $parts['host'];

        if (strtolower($host) === 'localhost') {
            return false;
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP)
            ? [$host]
            : self::resolveAll($host);

        if ($ips === []) {
            return false;
        }

        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                return false;
            }
        }

        return true;
    }

    /**
     * EA-4 (S-09): the address to connect to, checked, so the HTTP client can be pinned
     * to it (CURLOPT_RESOLVE) and a second DNS answer (rebinding) can never be used.
     * Null when the URL is not safe.
     *
     * @return array{host: string, port: int, ip: string}|null
     */
    public static function pinnedTarget(string $url): ?array
    {
        if (! self::isSafeUrl($url)) {
            return null;
        }

        $parts = parse_url($url);
        $host = (string) $parts['host'];
        $port = (int) ($parts['port'] ?? (strtolower((string) $parts['scheme']) === 'https' ? 443 : 80));
        $ip = filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) ? trim($host, '[]') : (self::resolveAll($host)[0] ?? null);

        return $ip === null ? null : ['host' => $host, 'port' => $port, 'ip' => $ip];
    }

    /** Special-use ranges PHP's private/reserved flags let through (EA-4, S-09). */
    private const DENIED_CIDRS = [
        '100.64.0.0/10',   // carrier-grade NAT
        '192.0.0.0/24',    // IETF protocol assignments
        '198.18.0.0/15',   // benchmarking
        '64:ff9b::/96',    // NAT64 (can wrap an internal IPv4)
        '64:ff9b:1::/48',
        '2002::/16',       // 6to4 (can wrap 127.0.0.1)
        '::ffff:0:0/96',   // IPv4-mapped
    ];

    public static function isPublicIp(string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        foreach (self::DENIED_CIDRS as $cidr) {
            if (IpUtils::checkIp($ip, $cidr)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<int, string>
     */
    private static function resolveAll(string $host): array
    {
        $records = @dns_get_record($host, DNS_A + DNS_AAAA);

        if (! is_array($records)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn (array $record) => $record['ip'] ?? $record['ipv6'] ?? null,
            $records,
        )));
    }
}
