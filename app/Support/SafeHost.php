<?php

namespace App\Support;

use RuntimeException;

/**
 * Finds the address of a mail server that an admin typed in, and refuses the server's own network.
 * The caller must connect to the address returned here, not to the name: a name can point somewhere else a second later.
 */
class SafeHost
{
    /** Tests give names an address here: fn (string $host): array. */
    public static ?\Closure $lookup = null;

    public static function address(string $host): string
    {
        $host = strtolower(trim($host));
        // Names only. This also refuses every number form of an address, such as 127.1 or 2130706433.
        if (! preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $host)) {
            throw new RuntimeException('Type the mail server as a name, such as smtp.example.com.');
        }
        $found = self::$lookup ? (self::$lookup)($host) : self::resolve($host);
        if (! $found) {
            throw new RuntimeException("The mail server {$host} was not found. Check the spelling.");
        }
        foreach ($found as $ip) {
            if (! self::isPublic($ip)) {
                throw new RuntimeException('This mail server is on a private network, so Packo does not connect to it.');
            }
        }

        return $found[0];
    }

    private static function resolve(string $host): array
    {
        $v4 = gethostbynamel($host) ?: [];
        $v6 = array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6');

        return [...$v4, ...$v6];
    }

    public static function isPublic(string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        $bytes = inet_pton($ip);
        if (strlen($bytes) === 4) {
            foreach (['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16',
                '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3'] as $range) {
                [$net, $bits] = explode('/', $range);
                if ((ip2long($ip) >> (32 - (int) $bits)) === (ip2long($net) >> (32 - (int) $bits))) {
                    return false;
                }
            }
        } elseif ((ord($bytes[0]) & 0xE0) !== 0x20 || str_starts_with($bytes, "\x20\x02") || str_starts_with($bytes, "\x20\x01\x00") || str_starts_with($bytes, "\x20\x01\x0d\xb8")) {
            // Only normal internet addresses (2000::/3), and none that carry an IPv4 address inside (6to4, Teredo).
            return false;
        }

        // The server's own public address leads back inside, past the firewall.
        return ! in_array($bytes, self::own(), true);
    }

    private static function own(): array
    {
        $own = [];
        foreach (function_exists('net_get_interfaces') ? (net_get_interfaces() ?: []) : [] as $card) {
            foreach ($card['unicast'] ?? [] as $a) {
                $own[] = isset($a['address']) ? @inet_pton($a['address']) : false;
            }
        }

        return array_filter($own);
    }
}
