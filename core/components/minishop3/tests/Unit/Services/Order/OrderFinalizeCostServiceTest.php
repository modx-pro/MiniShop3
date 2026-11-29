<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Unit\Services\Order;

use MiniShop3\MiniShop3;
use MiniShop3\Model\msOrder;
use MiniShop3\Services\Order\ManagerOrderCostRecalculator;
use MiniShop3\Services\Order\OrderFinalizeService;
use MiniShop3\Tests\RecordingMsOrder;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

/**
 * #1103: finalize must use the same DI recalculator as the manager button.
 */
final class OrderFinalizeCostServiceTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(modX::class, false)) {
            require_once dirname(__DIR__, 3) . '/stubs/ModxStub.php';
        }
        require_once dirname(__DIR__, 3) . '/RecordingMsOrder.php';
    }

    public function testInjectedRecalculatorIsUsedWithCostOptions(): void
    {
        $fake = $this->recalculator();
        $service = $this->service(null, $fake);

        $result = $service->costs($this->order(), [
            'cost_mode' => 'manual',
            'manual_delivery_cost' => 15.0,
        ]);

        self::assertSame(1, $fake->calls);
        self::assertSame(['mode' => 'manual', 'manual_delivery_cost' => 15.0], $fake->options);
        self::assertTrue($result['success']);
        self::assertSame(115.0, $result['data']['total_cost']);
    }

    public function testRecalculatorIsTakenFromDiWhenNotInjected(): void
    {
        $fake = $this->recalculator();
        $service = $this->service($fake, null);

        $result = $service->costs($this->order(), []);

        self::assertSame(1, $fake->calls);
        self::assertSame([], $fake->options);
        self::assertTrue($result['success']);
    }

    private function recalculator(): ManagerOrderCostRecalculator
    {
        $modx = new modX();
        /** @var MiniShop3 $ms3 */
        $ms3 = $this->createStub(MiniShop3::class);

        return new class ($modx, $ms3) extends ManagerOrderCostRecalculator {
            public int $calls = 0;
            /** @var array<string, mixed> */
            public array $options = [];

            public function calculateBreakdown(msOrder $order, array $options = []): array
            {
                $this->calls++;
                $this->options = $options;

                return [
                    'success' => true,
                    'data' => [
                        'breakdown' => [
                            'cart_cost' => 100.0,
                            'delivery_cost' => 15.0,
                            'payment_cost' => 0.0,
                            'cost' => 115.0,
                            'weight' => 1.5,
                        ],
                        'warnings' => [],
                    ],
                ];
            }
        };
    }

    private function service(
        ?ManagerOrderCostRecalculator $di,
        ?ManagerOrderCostRecalculator $injected
    ): OrderFinalizeService {
        $modx = new class ($di) extends modX {
            public function __construct(private ?ManagerOrderCostRecalculator $di)
            {
                parent::__construct();
            }

            public function services(): object
            {
                $di = $this->di;

                return new class ($di) {
                    public function __construct(private ?ManagerOrderCostRecalculator $di)
                    {
                    }

                    public function has(string $key): bool
                    {
                        return $key === 'ms3_manager_order_cost_recalculator' && $this->di !== null;
                    }

                    public function get(string $key): mixed
                    {
                        return $this->di;
                    }
                };
            }
        };
        // modX::services is a dynamic property in the lightweight stub.
        $modx->services = $modx->services();

        /** @var MiniShop3 $ms3 */
        $ms3 = $this->createStub(MiniShop3::class);
        $ms3->utils = new class {
            public function success($message = '', $data = [], $placeholders = []): array
            {
                return ['success' => true, 'message' => $message, 'data' => $data];
            }

            public function error($message = '', $data = [], $placeholders = []): array
            {
                return ['success' => false, 'message' => $message, 'data' => $data];
            }
        };

        return new class ($modx, $ms3, $injected) extends OrderFinalizeService {
            public function __construct(
                modX $modx,
                MiniShop3 $ms3,
                ?ManagerOrderCostRecalculator $injected
            ) {
                parent::__construct($modx, $ms3, null, $injected);
            }

            /** @param array<string, mixed> $options */
            public function costs(msOrder $order, array $options = []): array
            {
                return $this->calculateCosts($order, $options);
            }
        };
    }

    private function order(): msOrder
    {
        return new RecordingMsOrder(['id' => 42]);
    }
}
