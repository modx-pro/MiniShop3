<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Unit\Services\Payment;

use MiniShop3\Services\Payment\PaymentLinkExpiry;
use PHPUnit\Framework\TestCase;

final class PaymentLinkExpiryTest extends TestCase
{
    public function testMillisecondsAreNormalizedToSeconds(): void
    {
        $now = time();
        self::assertSame($now, PaymentLinkExpiry::timestamp(['expires_at' => $now * 1000]));
    }

    public function testUnparseableValueDoesNotMaskValidExpiry(): void
    {
        $now = time();
        self::assertSame(
            $now,
            PaymentLinkExpiry::timestamp([
                'expires_at' => 'not-a-date',
                'expirationDate' => $now,
            ])
        );
    }

    public function testOnlyUnparseableExpiryFailsClosed(): void
    {
        self::assertSame(0, PaymentLinkExpiry::timestamp(['expires_at' => 'not-a-date']));
    }

    public function testStripRemovesAllManagedExpiryKeys(): void
    {
        $payload = [
            'order_id' => 1,
            'expirationDate' => 'x',
            'expires_at' => 1,
            'payment_link_saved_at' => 1,
            'payment_link' => 'https://pay.example/x',
        ];
        self::assertSame(
            ['order_id' => 1, 'payment_link' => 'https://pay.example/x'],
            PaymentLinkExpiry::strip($payload)
        );
    }
}
