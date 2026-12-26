<?php

namespace App\Rules;

use App\Services\Core\HostResolver;
use Illuminate\Contracts\Validation\Rule;

/**
 * Validates that a value is an http(s) URL whose host resolves only to
 * public, routable IP addresses. Rejects:
 *   - any non-http(s) scheme (file://, gopher://, ftp://, ...)
 *   - IP literals in private / loopback / link-local / reserved ranges
 *   - hostnames that resolve (any A/AAAA record) to a private IP
 *
 * Used to block SSRF on operator-supplied webhook URLs (AWS IMDS at
 * 169.254.169.254, localhost services, internal network probes).
 *
 * Best-effort: not immune to DNS rebinding between validation time
 * and actual fetch. Pair with a runtime check at the request site.
 */
class PublicHttpUrl implements Rule
{
    /** 64:ff9b:1::/48 is not globally reachable, and the position of the IPv4 address in it depends on the network (RFC 8215). */
    private const NAT64_LOCAL_USE = '0064ff9b0001';

    public function passes($attribute, $value): bool
    {
        if (! is_string($value) || $value === '') {
            return false;
        }
        $parts = parse_url($value);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        if (! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return false;
        }
        $ips = self::resolveHost($parts['host']);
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
     * @return string[] the address itself for an IP literal, else what the name resolves to (empty when it does not resolve)
     */
    public static function resolveHost(string $host): array
    {
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        return app(HostResolver::class)->resolve($host);
    }

    /**
     * $allowPrivate keeps private networks while still refusing loopback, link-local and reserved ranges.
     */
    public static function isPublicIp(string $ip, bool $allowPrivate = false): bool
    {
        if ($ip === '0.0.0.0' || $ip === '::') {
            return false;
        }

        $flags = $allowPrivate ? FILTER_FLAG_NO_RES_RANGE : FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (filter_var($ip, FILTER_VALIDATE_IP, $flags) === false) {
            return false;
        }
        $hex = bin2hex((string) inet_pton($ip));
        if (str_starts_with($hex, self::NAT64_LOCAL_USE)) {
            return false;
        }

        return collect(self::embeddedIpv4($hex))->every(fn (string $ipv4) => self::isPublicIp($ipv4, $allowPrivate));
    }

    /**
     * filter_var() reads an IPv6 address as such: the IPv4 address a translated one leads to is checked on its own.
     *
     * @return string[]
     */
    private static function embeddedIpv4(string $hex): array
    {
        $words = match (true) {
            strlen($hex) !== 32 => [],
            // IPv4-compatible (RFC 4291, 2.5.5.1) and NAT64 (RFC 6052, 2.1).
            str_starts_with($hex, str_repeat('0', 24)), str_starts_with($hex, '0064ff9b'.str_repeat('0', 16)) => [hexdec(substr($hex, 24))],
            // 6to4 (RFC 3056, 2).
            str_starts_with($hex, '2002') => [hexdec(substr($hex, 4, 8))],
            // Teredo (RFC 4380, 4): the server, then the client with every bit reversed.
            str_starts_with($hex, '20010000') => [hexdec(substr($hex, 8, 8)), hexdec(substr($hex, 24)) ^ 0xFFFFFFFF],
            default => [],
        };

        return array_map('long2ip', $words);
    }

    public function message(): string
    {
        return __('validation.public_http_url');
    }
}
