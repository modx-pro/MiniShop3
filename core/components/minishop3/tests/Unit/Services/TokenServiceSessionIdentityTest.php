<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Unit\Services;

use MiniShop3\Services\TokenService;
use PHPUnit\Framework\TestCase;

/**
 * Фиксация сессии: при смене личности в $_SESSION меняется PHPSESSID
 * (GHSA-pvmm-gph9-c3g6).
 */
final class TokenServiceSessionIdentityTest extends TestCase
{
    public function testGuestToGuestDoesNotRegenerate(): void
    {
        self::assertFalse(TokenService::sessionIdentityChanged(0, 0));
    }

    public function testGuestToCustomerRegenerates(): void
    {
        self::assertTrue(TokenService::sessionIdentityChanged(0, 5));
    }

    public function testCustomerToGuestRegenerates(): void
    {
        self::assertTrue(TokenService::sessionIdentityChanged(5, 0));
    }

    public function testSameCustomerDoesNotRegenerate(): void
    {
        self::assertFalse(TokenService::sessionIdentityChanged(5, 5));
    }

    public function testDifferentCustomerRegenerates(): void
    {
        self::assertTrue(TokenService::sessionIdentityChanged(5, 6));
    }
}
