<?php

namespace App\Support;

use InvalidArgumentException;

class NetworkGuard
{
    /**
     * Assert that an outbound FTP/SFTP/webhook host is safe to connect to (SSRF guard).
     * Rejects loopback, private, link-local, metadata, and internal hostnames.
     */
    public static function assertSafeHost(string $host, int $port = 21): void
    {
        $host = trim($host);
        if ($host === '' || preg_match('/[\s\x00-\x1F\x7F]/', $host) === 1) {
            throw new InvalidArgumentException('Invalid destination host.');
        }

        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Invalid destination port.');
        }

        // Strip IPv6 brackets if present
        $bare = trim($host, '[]');
        $lower = strtolower($bare);

        if (
            $lower === 'localhost'
            || str_ends_with($lower, '.localhost')
            || str_ends_with($lower, '.local')
            || str_ends_with($lower, '.internal')
            || str_ends_with($lower, '.arpa')
        ) {
            throw new InvalidArgumentException('Internal or local hosts are not permitted.');
        }

        if (filter_var($bare, FILTER_VALIDATE_IP) !== false) {
            if (! self::isPublicIp($bare)) {
                throw new InvalidArgumentException('Private or reserved IP addresses are not permitted.');
            }

            return;
        }

        // Reject single-label hostnames (e.g., docker service names like "redis", "postgres")
        if (! str_contains($bare, '.')) {
            throw new InvalidArgumentException('Single-label internal hostnames are not permitted.');
        }

        $ips = self::resolveIps($bare);
        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                throw new InvalidArgumentException('Destination host resolves to a private or reserved IP address.');
            }
        }
    }

    /**
     * Assert that an outbound webhook URL is HTTP(S) and targets a safe public host.
     */
    public static function assertSafeWebhookUrl(string $url): void
    {
        $url = trim($url);
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw new InvalidArgumentException('Invalid webhook URL.');
        }

        $scheme = strtolower($parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('Webhook URL must use http or https.');
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        self::assertSafeHost($parts['host'], $port);
    }

    public static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        // Block IPv4-mapped IPv6 addresses (e.g. ::ffff:127.0.0.1)
        if (str_contains($ip, ':') && str_starts_with(strtolower($ip), '::ffff:')) {
            $v4 = substr($ip, 7);
            if (filter_var($v4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                return self::isPublicIp($v4);
            }
        }

        // Block CGNAT 100.64.0.0/10 and "this network" 0.0.0.0/8 explicitly
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($ip);
            if ($long !== false) {
                $unsigned = (int) sprintf('%u', $long);
                // 0.0.0.0/8
                if ($unsigned >= 0 && $unsigned <= 16777215) {
                    return false;
                }
                // 100.64.0.0/10
                if ($unsigned >= 1681915904 && $unsigned <= 1686110207) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @return array<int, string>
     */
    private static function resolveIps(string $host): array
    {
        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $rec) {
                if (! empty($rec['ip'])) {
                    $ips[] = $rec['ip'];
                } elseif (! empty($rec['ipv6'])) {
                    $ips[] = $rec['ipv6'];
                }
            }
        }

        if ($ips === []) {
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) {
                $ips = $v4;
            }
        }

        return array_values(array_unique($ips));
    }
}
