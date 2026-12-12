<?php

declare(strict_types=1);

namespace IndianOpinion\CommentDraftReplies\Generation;

/**
 * Guards the provider base URL against server-side requests to private
 * networks. The request carries the provider key, so by default a host
 * that is, or resolves to, a loopback, private, link-local, shared or
 * reserved address is refused. A self-hosted provider on such an address
 * needs the "Allow a local provider" setting.
 */
final class ProviderUrl
{
    /**
     * Resolver: host name in, list of IP addresses out. Null uses the
     * system resolver for A records (gethostbynamel). Tests and sites that
     * need AAAA checks can set their own.
     *
     * @var (\Closure(string): list<string>)|null
     */
    public static ?\Closure $resolver = null;

    /**
     * Null when the URL's host is a public address, else why not:
     * `local_host` (localhost names, or an address literal that is not
     * public) or `local_dns` (a name that resolves to one). With $resolve
     * false no DNS lookup is made, for cheap checks on every page load.
     */
    public static function unsafeReason(string $url, bool $resolve = true): ?string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $host = rtrim(trim($host, '[]'), '.');
        if ($host === '') {
            return 'local_host';
        }
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return 'local_host';
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::isPublicIp($host) ? null : 'local_host';
        }
        if (!$resolve) {
            return null;
        }
        foreach (self::resolve($host) as $ip) {
            if (!self::isPublicIp($ip)) {
                return 'local_dns';
            }
        }

        return null;
    }

    public static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        $packed = inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16) {
            // IPv4-mapped (::ffff:a.b.c.d): judge the IPv4 address.
            if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
                $v4 = inet_ntop(substr($packed, 12));

                return is_string($v4) && self::isPublicIp($v4);
            }
            // Unique local fc00::/7 and link-local fe80::/10.
            $first = ord($packed[0]);
            $second = ord($packed[1]);

            return ($first & 0xfe) !== 0xfc && !($first === 0xfe && ($second & 0xc0) === 0x80);
        }
        $long = (int) ip2long($ip);
        // Not covered by every PHP version's reserved range: 0.0.0.0/8,
        // 100.64.0.0/10 (shared address space), 169.254.0.0/16, 127.0.0.0/8.
        foreach ([['0.0.0.0', 8], ['100.64.0.0', 10], ['169.254.0.0', 16], ['127.0.0.0', 8]] as [$net, $bits]) {
            $mask = -1 << (32 - $bits);
            if (($long & $mask) === ((int) ip2long($net) & $mask)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        if (self::$resolver !== null) {
            return (self::$resolver)($host);
        }
        $ips = gethostbynamel($host);

        return is_array($ips) ? $ips : [];
    }
}
