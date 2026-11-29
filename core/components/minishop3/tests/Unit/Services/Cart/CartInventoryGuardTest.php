<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Unit\Services\Cart;

use MiniShop3\Model\msOrder;
use MiniShop3\Services\Cart\CartInventoryGuard;
use MiniShop3\Services\Inventory\ProductStockInventory;
use MiniShop3\Tests\Support\InMemoryInventoryStockStore;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

/**
 * #809: cart stock guard behaviour. Unit level: in-memory inventory, no MODX DB.
 */
final class CartInventoryGuardTest extends TestCase
{
    /** @var array<string, array<string, mixed>> */
    private array $events = [];

    protected function setUp(): void
    {
        if (!class_exists(modX::class, false)) {
            require_once dirname(__DIR__, 3) . '/stubs/ModxStub.php';
        }
        $this->events = [];
    }

    public function testDisabledInventorySkipsCheck(): void
    {
        $guard = $this->guard(false, true, 5);
        $result = $guard->check($this->draft(), [], 7, 'ms7', 50);

        self::assertTrue($result['allowed']);
        self::assertSame(0.0, $result['available']);
        self::assertSame([], $this->events);
    }

    public function testDisabledCartCheckSkipsCheck(): void
    {
        $guard = $this->guard(true, false, 5);
        $result = $guard->check($this->draft(), [], 7, 'ms7', 50);

        self::assertTrue($result['allowed']);
        self::assertSame([], $this->events);
    }

    public function testAddWithinStockAndBeyondStock(): void
    {
        $guard = $this->guard(true, true, 5);

        self::assertTrue($guard->check($this->draft(), [], 7, 'ms7', 5)['allowed']);
        $denied = $guard->check($this->draft(), [], 7, 'ms7', 6);
        self::assertFalse($denied['allowed']);
        self::assertSame(5.0, $denied['available']);
        self::assertSame(0.0, $denied['in_cart']);
    }

    public function testVariantsOfSameProductShareTheSameStock(): void
    {
        $guard = $this->guard(true, true, 10);
        $cart = [
            'ms7-red' => ['product_id' => 7, 'count' => 4],
            'ms7-blue' => ['product_id' => 7, 'count' => 3],
            'ms8' => ['product_id' => 8, 'count' => 6],
        ];

        $denied = $guard->check($this->draft(), $cart, 7, 'ms7-red', 8, 4);
        self::assertFalse($denied['allowed']);
        self::assertSame(3.0, $denied['in_cart']);
        self::assertTrue($guard->check($this->draft(), $cart, 7, 'ms7-red', 7, 4)['allowed']);
    }

    public function testDecreaseIsAlwaysAllowedEvenWhenStockFell(): void
    {
        $guard = $this->guard(true, true, 5);
        $cart = ['ms7' => ['product_id' => 7, 'count' => 8]];

        self::assertTrue($guard->check($this->draft(), $cart, 7, 'ms7', 7, 8)['allowed']);
        self::assertFalse($guard->check($this->draft(), $cart, 7, 'ms7', 9, 8)['allowed']);
    }

    public function testZeroAndNullStockRejectAdd(): void
    {
        self::assertFalse($this->guard(true, true, 0)->check($this->draft(), [], 7, 'ms7', 1)['allowed']);
        self::assertFalse($this->guard(true, true, null)->check($this->draft(), [], 7, 'ms7', 1)['allowed']);
    }

    public function testEventCanOverrideDecisionAndCount(): void
    {
        $guard = $this->guard(true, true, 2, [
            'allowed' => true,
            'count' => 2,
        ]);
        $allowed = $guard->check($this->draft(), [], 7, 'ms7', 50);
        self::assertTrue($allowed['allowed']);
        self::assertSame(2, $allowed['count']);
        self::assertSame('msOnCartInventoryCheck', $this->events[0]['name']);
        self::assertSame(50, $this->events[0]['params']['requested']);
        self::assertSame(2.0, $this->events[0]['params']['available']);

        $guard = $this->guard(true, true, 100, ['allowed' => false]);
        self::assertFalse($guard->check($this->draft(), [], 7, 'ms7', 1)['allowed']);
    }

    public function testEventCancellationDenies(): void
    {
        $guard = $this->guard(true, true, 100, [], 'plugin refused');
        $result = $guard->check($this->draft(), [], 7, 'ms7', 1);

        self::assertFalse($result['allowed']);
        self::assertSame('event', $result['reason']);
        self::assertSame('plugin refused', $result['message']);
    }

    /**
     * @param array<string, mixed> $returnedValues
     */
    public function testBooleanCancellationDeniesWithoutTreatingItAsLexiconKey(): void
    {
        $modx = new class extends modX {
            /** @var object */
            public $event;

            public function __construct()
            {
                parent::__construct();
                $this->event = (object) ['returnedValues' => null];
            }

            public function getOption($key, $options = null, $default = null, $skipEmpty = false)
            {
                return match ((string) $key) {
                    'ms3_inventory_enabled', 'ms3_inventory_cart_check' => true,
                    default => $default,
                };
            }

            public function invokeEvent($eventName, $params = [])
            {
                return [false];
            }
        };
        $inventory = new ProductStockInventory(new InMemoryInventoryStockStore());
        $guard = new CartInventoryGuard($modx, $inventory);

        $result = $guard->check($this->draft(), [], 7, 'ms7', 1);

        self::assertFalse($result['allowed']);
        self::assertSame('event', $result['reason']);
        self::assertSame('', $result['message']);
    }

    private function guard(
        bool $inventoryEnabled,
        bool $cartCheck,
        ?float $stock,
        array $returnedValues = [],
        string $eventMessage = ''
    ): CartInventoryGuard {
        $store = new InMemoryInventoryStockStore();
        if ($stock !== null) {
            $store->seedStock(7, $stock);
        }
        $inventory = new ProductStockInventory($store);

        $modx = new class ($inventoryEnabled, $cartCheck, $returnedValues, $eventMessage, $this->events) extends modX {
            /** @var object */
            public $event;

            /**
             * @param array<string, mixed> $returnedValues
             * @param array<string, array<string, mixed>> $events
             */
            public function __construct(
                private bool $inventoryEnabled,
                private bool $cartCheck,
                private array $returnedValues,
                private string $eventMessage,
                private array &$events,
            ) {
                parent::__construct();
                $this->event = (object) ['returnedValues' => null];
            }

            public function getOption($key, $options = null, $default = null, $skipEmpty = false)
            {
                return match ((string) $key) {
                    'ms3_inventory_enabled' => $this->inventoryEnabled,
                    'ms3_inventory_cart_check' => $this->cartCheck,
                    default => $default,
                };
            }

            public function invokeEvent($eventName, $params = [])
            {
                $this->events[] = ['name' => $eventName, 'params' => $params];
                $this->event->returnedValues = $this->returnedValues;

                return $this->eventMessage === '' ? [] : [$this->eventMessage];
            }
        };

        return new CartInventoryGuard($modx, $inventory);
    }

    private function draft(): msOrder
    {
        return $this->createStub(msOrder::class);
    }
}
