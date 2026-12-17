<?php

namespace MiniShop3\Utils;

/**
 * IP address / CIDR matching shared by proxy trust and public-host checks.
 */
final class IpRange
{
    /**
     * Does the address belong to the range? Accepts a single address or CIDR.
     */
    public static function matches(string $ip, string $range): bool
    {
        $ip = self::normalizeMappedIpv4($ip);

        if (!str_contains($range, '/')) {
            $range = self::normalizeMappedIpv4($range);
            $ipBinary = @inet_pton($ip);
            $rangeBinary = @inet_pton($range);

            return $ipBinary !== false && $rangeBinary !== false && $ipBinary === $rangeBinary;
        }

        [$network, $prefix] = explode('/', $range, 2);
        if (!ctype_digit($prefix)) {
            return false;
        }

        $prefixLength = (int) $prefix;
        $normalizedNetwork = self::normalizeMappedIpv4($network);

        if ($normalizedNetwork !== $network) {
            // ::ffff:0:0/96 is the whole IPv4 space: shift the prefix into IPv4.
            if ($prefixLength < 96) {
                return false;
            }
            $prefixLength -= 96;
        }

        return self::contains($ip, $normalizedNetwork, $prefixLength);
    }

    /**
     * Does the address belong to the network with the given prefix length?
     */
    public static function contains(string $ip, string $network, int $prefix): bool
    {
        $ipBinary = @inet_pton($ip);
        $networkBinary = @inet_pton($network);

        if ($ipBinary === false || $networkBinary === false) {
            return false;
        }

        if (strlen($ipBinary) !== strlen($networkBinary)) {
            return false;
        }

        if ($prefix < 0 || $prefix > strlen($ipBinary) * 8) {
            return false;
        }

        $wholeBytes = intdiv($prefix, 8);
        $restBits = $prefix % 8;

        if ($wholeBytes > 0 && strncmp($ipBinary, $networkBinary, $wholeBytes) !== 0) {
            return false;
        }

        if ($restBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $restBits)) & 0xFF;

        return (ord($ipBinary[$wholeBytes]) & $mask) === (ord($networkBinary[$wholeBytes]) & $mask);
    }

    /**
     * ::ffff:a.b.c.d is an IPv4 peer; normalise it to a.b.c.d.
     *
     * Only the mapped ::ffff:0:0/96 prefix is converted. IPv4-compatible
     * addresses (::a.b.c.d) are not IPv4 for our purposes: ::1 must not
     * become 0.0.0.1 and match an unrelated trusted IPv4 range.
     */
    public static function normalizeMappedIpv4(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return $ip;
        }

        $mappedPrefix = str_repeat("\0", 10) . "\xff\xff";
        if (!str_starts_with($packed, $mappedPrefix)) {
            return $ip;
        }

        $ipv4 = inet_ntop(substr($packed, 12, 4));

        return $ipv4 !== false ? $ipv4 : $ip;
    }
}
