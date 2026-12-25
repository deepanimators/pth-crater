<?php

namespace Modules\PublicApi\Support;

use InvalidArgumentException;

/**
 * SSRF guard for outbound webhook URLs. Used twice: when an endpoint is registered/updated AND right before every
 * delivery (DNS can change). The delivery connects to the IP that was validated (curl CURLOPT_RESOLVE pin), so a
 * hostname that flips to 127.0.0.1 / 169.254.169.254 between check and connect (DNS rebinding) cannot reach it.
 *
 * Rules: https only in production (http allowed elsewhere for local development), port 443/8443 only in
 * production, no credentials in the URL, no single-label / .local / .internal / localhost names, and EVERY resolved
 * address must be globally routable (private, loopback, link-local, CGNAT, documentation, multicast, reserved,
 * IPv4-mapped/NAT64/6to4/Teredo IPv6 are all refused).
 */
class Ssrf
{
    /** Test seam: callable(string $host): string[] */
    public static $resolver;

    protected const V4_BLOCKED = [
        ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16],
        ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.88.99.0', 24], ['192.168.0.0', 16],
        ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4],
    ];

    protected const V6_BLOCKED = [['2001:db8::', 32], ['2002::', 16], ['2001::', 32]];

    /** @return array{scheme:string,host:string,port:int,ips:string[]} */
    public static function validate(string $url): array
    {
        $production = app()->environment('production');

        if ($url === '' || strlen($url) > 500) {
            throw new InvalidArgumentException('url_invalid');
        }

        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host']) || empty($parts['scheme'])) {
            throw new InvalidArgumentException('url_invalid');
        }

        $scheme = strtolower($parts['scheme']);
        if (! in_array($scheme, $production ? ['https'] : ['https', 'http'], true)) {
            throw new InvalidArgumentException($production ? 'https_required' : 'url_scheme_not_allowed');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('url_credentials_not_allowed');
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($production && ! in_array($port, [443, 8443], true)) {
            throw new InvalidArgumentException('port_not_allowed');
        }

        $host = strtolower(trim($parts['host'], '[]'));
        $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;

        if (! $isIp) {
            if ($host === 'localhost' || ! str_contains($host, '.') || preg_match('/\.(localhost|local|internal|localdomain|home|lan|corp)$/', $host)) {
                throw new InvalidArgumentException('host_not_allowed');
            }
            if (! preg_match('/^[a-z0-9.\-]+$/', $host)) {
                throw new InvalidArgumentException('host_not_allowed');
            }
        }

        $ips = $isIp ? [$host] : self::resolve($host);
        if (! $ips) {
            throw new InvalidArgumentException('dns_unresolvable');
        }

        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                throw new InvalidArgumentException('address_not_allowed');
            }
        }

        return ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'ips' => array_values($ips)];
    }

    /** @return string[] */
    protected static function resolve(string $host): array
    {
        if (self::$resolver) {
            return (array) call_user_func(self::$resolver, $host);
        }

        $ips = [];
        foreach ((array) @dns_get_record($host, DNS_A | DNS_AAAA) as $record) {
            if (! empty($record['ip'])) {
                $ips[] = $record['ip'];
            } elseif (! empty($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        if (! $ips) {
            $ips = (array) (@gethostbynamel($host) ?: []);
        }

        return array_values(array_unique($ips));
    }

    public static function isPublicIp(string $ip): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }

        if (strlen($bin) === 4) {
            foreach (self::V4_BLOCKED as [$net, $bits]) {
                if (self::inCidr($bin, inet_pton($net), $bits)) {
                    return false;
                }
            }

            return true;
        }

        // IPv6: only global unicast 2000::/3, minus documentation / 6to4 / Teredo. Everything else (::1, ::ffff:x,
        // 64:ff9b::/96, fc00::/7, fe80::/10, ff00::/8 ...) is refused.
        if (! self::inCidr($bin, inet_pton('2000::'), 3)) {
            return false;
        }
        foreach (self::V6_BLOCKED as [$net, $bits]) {
            if (self::inCidr($bin, inet_pton($net), $bits)) {
                return false;
            }
        }

        return true;
    }

    protected static function inCidr(string $bin, string $net, int $bits): bool
    {
        $full = intdiv($bits, 8);
        if ($full && substr($bin, 0, $full) !== substr($net, 0, $full)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($bin[$full]) & $mask) === (ord($net[$full]) & $mask);
    }
}
