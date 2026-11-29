<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Unit\Regression;

use MiniShop3\MiniShop3;
use MiniShop3\Services\Cart\CartItemManager;
use MiniShop3\Services\Order\OrderCostEngine;
use MiniShop3\Tests\Stubs\StubMsDelivery;
use MiniShop3\Tests\Stubs\StubMsPayment;
use MODX\Revolution\modX;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * #821: pricing regressions are combinations, not isolated formulas.
 *
 * Level: Unit (no DB). Covers cart aggregation -> delivery -> payment surcharge,
 * including free-delivery thresholds, percent adjustments and rounding.
 */
#[Group('regression')]
final class PricingCombinationRegressionTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(modX::class, false)) {
            require_once dirname(__DIR__, 2) . '/stubs/ModxStub.php';
        }
        require_once dirname(__DIR__, 2) . '/stubs/StubMsDelivery.php';
        require_once dirname(__DIR__, 2) . '/stubs/StubMsPayment.php';
    }

    #[DataProvider('combinations')]
    public function testCartDeliveryAndPaymentCombination(
        array $items,
        array $delivery,
        string $paymentPrice,
        float $expectedCart,
        float $expectedDelivery,
        float $expectedTotal,
    ): void {
        $modx = new modX();
        /** @var MiniShop3 $ms3 */
        $ms3 = $this->createStub(MiniShop3::class);
        $manager = new CartItemManager($modx, $ms3);
        $status = $manager->calculateStatus($items);

        self::assertSame($expectedCart, round((float) $status['total_cost'], 6), 'cart cost');
        self::assertSame((float) $status['total_count'], (float) array_sum(array_column($items, 'count')), 'cart count');
        $expectedDiscount = array_sum(array_map(static fn(array $i): float => (float) ($i['properties']['discount_price'] ?? 0) * (int) $i['count'], $items));
        self::assertSame((float) $expectedDiscount, (float) $status['total_discount'], 'cart discount');

        $deliveryCost = OrderCostEngine::calculateDefaultDeliveryCost(
            $modx,
            new StubMsDelivery($delivery),
            (float) $status['total_cost'],
            (float) $status['total_weight']
        );
        self::assertSame($expectedDelivery, $deliveryCost, 'delivery cost');

        $payment = new StubMsPayment(['id' => 9, 'price' => $paymentPrice]);
        $base = OrderCostEngine::paymentCommissionBase((float) $status['total_cost']);
        $surcharge = OrderCostEngine::calculatePaymentSurcharge($modx, $payment, $base);
        $total = OrderCostEngine::calculatePaymentTotal($base + $deliveryCost, $surcharge);

        self::assertSame($expectedTotal, round($total, 6), 'order total');
    }

    /**
     * @return iterable<string, array{0: array, 1: array, 2: string, 3: float, 4: float, 5: float}>
     */
    public static function combinations(): iterable
    {
        yield 'fixed delivery + percent payment + discount' => [
            [
                ['count' => 2, 'cost' => 50.0, 'weight' => 0.5, 'properties' => ['discount_price' => 1.0]],
            ],
            ['id' => 1, 'price' => 10.0, 'weight_price' => 5.0, 'free_delivery_amount' => 0],
            '3%',
            50.0,
            15.0,
            66.5,
        ];

        yield 'free delivery threshold + percent payment' => [
            [
                ['count' => 2, 'cost' => 100.0, 'weight' => 2.0, 'properties' => []],
            ],
            ['id' => 2, 'price' => 25.0, 'weight_price' => 10.0, 'free_delivery_amount' => 100.0],
            '10%',
            100.0,
            0.0,
            110.0,
        ];

        yield 'percent delivery + fixed payment' => [
            [
                ['count' => 2, 'cost' => 200.0, 'weight' => 0.0, 'properties' => []],
            ],
            ['id' => 3, 'price' => '5%', 'weight_price' => 0.0, 'free_delivery_amount' => 0],
            '20',
            200.0,
            10.0,
            230.0,
        ];

        yield 'fractional prices keep precision until the final total' => [
            [
                ['count' => 3, 'cost' => 33.33, 'weight' => 0.1, 'properties' => []],
            ],
            ['id' => 4, 'price' => 0, 'weight_price' => 0.0, 'free_delivery_amount' => 0],
            '2.5%',
            33.33,
            0.0,
            34.16325,
        ];

        yield 'two positions aggregate before delivery threshold' => [
            [
                ['count' => 1, 'cost' => 40.0, 'weight' => 1.0, 'properties' => []],
                ['count' => 2, 'cost' => 60.0, 'weight' => 0.5, 'properties' => []],
            ],
            ['id' => 5, 'price' => 0, 'weight_price' => 2.0, 'free_delivery_amount' => 120.0],
            '0',
            100.0,
            4.0,
            104.0,
        ];
    }
}
