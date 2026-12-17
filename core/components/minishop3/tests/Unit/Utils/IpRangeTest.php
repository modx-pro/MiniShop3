<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Unit\Utils;

use MiniShop3\Utils\IpRange;
use PHPUnit\Framework\TestCase;

final class IpRangeTest extends TestCase
{
    public function testIpv4Range(): void
    {
        self::assertTrue(IpRange::matches('10.1.2.3', '10.0.0.0/8'));
        self::assertFalse(IpRange::matches('11.1.2.3', '10.0.0.0/8'));
        self::assertTrue(IpRange::matches('10.0.0.5', '10.0.0.5'));
        self::assertFalse(IpRange::matches('10.0.0.6', '10.0.0.5'));
    }

    public function testIpv6Range(): void
    {
        self::assertTrue(IpRange::matches('2a06:98c0::1', '2a06:98c0::/29'));
        self::assertFalse(IpRange::matches('2001:db8::1', '2a06:98c0::/29'));
    }

    public function testZeroPrefixMatchesSameFamily(): void
    {
        self::assertTrue(IpRange::matches('203.0.113.9', '0.0.0.0/0'));
        self::assertTrue(IpRange::matches('2001:db8::1', '::/0'));
        self::assertFalse(IpRange::matches('203.0.113.9', '::/0'));
    }

    public function testMalformedRangeDoesNotMatch(): void
    {
        self::assertFalse(IpRange::matches('10.0.0.5', '10.0.0.0/'));
        self::assertFalse(IpRange::matches('10.0.0.5', '10.0.0.0/abc'));
        self::assertFalse(IpRange::matches('10.0.0.5', '10.0.0.0/33'));
        self::assertFalse(IpRange::matches('10.0.0.5', 'not-an-ip'));
        self::assertFalse(IpRange::matches('10.0.0.5', ''));
    }

    public function testMappedIpv4PeerMatchesIpv4Range(): void
    {
        self::assertTrue(IpRange::matches('::ffff:10.0.0.5', '10.0.0.0/8'));
        self::assertTrue(IpRange::matches('10.0.0.5', '::ffff:10.0.0.0/104'));
        self::assertTrue(IpRange::matches('10.0.0.5', '::ffff:0:0/96'));
    }

    public function testIpv4CompatibleIpv6IsNotIpv4(): void
    {
        // ::1 must not become 0.0.0.1 and match 0.0.0.0/8.
        self::assertFalse(IpRange::matches('::1', '0.0.0.0/8'));
        self::assertSame('::1', IpRange::normalizeMappedIpv4('::1'));
        self::assertSame('10.0.0.5', IpRange::normalizeMappedIpv4('::ffff:10.0.0.5'));
    }
}
