<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Integration\Cart;

use MiniShop3\Model\msProduct;
use MiniShop3\Services\Cart\CartInventoryGuard;
use MiniShop3\Services\Inventory\ProductStockInventory;
use MiniShop3\Tests\RecordingMsOrder;
use MiniShop3\Tests\Support\InMemoryInventoryStockStore;
use MiniShop3\Tests\Support\OrderProductSqliteStore;
use MiniShop3\Tests\Support\SqliteDraftCartHarnessTrait;
use MiniShop3\Tests\Support\SqliteDraftCartProduct;
use MODX\Revolution\modX;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * #809: CartMutationHandler actually calls the guard and exposes its decision.
 * Level: Integration (SQLite draft store, recording guard).
 */
#[Group('regression')]
final class CartInventoryGuardWiringTest extends TestCase
{
    use SqliteDraftCartHarnessTrait;

    protected function setUp(): void
    {
        if (!class_exists(modX::class, false)) {
            require_once dirname(__DIR__, 2) . '/stubs/ModxStub.php';
        }
        require_once dirname(__DIR__, 2) . '/support/OrderProductSqliteStore.php';
        require_once dirname(__DIR__, 2) . '/RecordingMsOrder.php';
    }

    public function testDeniedAddDoesNotChangeTheCartAndReturnsStockDetails(): void
    {
        $store = new OrderProductSqliteStore();
        $guard = $this->guard(false);
        $cart = $this->makeCart($store, $guard);

        $result = $cart->add(11, 5, ['color' => 'red']);

        self::assertFalse($result['success']);
        self::assertSame(1.0, $result['data']['available']);
        self::assertSame(11, $result['data']['product_id']);
        self::assertSame(0, $store->countAll());
        self::assertNotSame('', $guard->calls[0]['product_key']);
        self::assertSame(5, $guard->calls[0]['requested']);
    }

    public function testAddingToExistingLineChecksOnlyOnce(): void
    {
        $store = new OrderProductSqliteStore();
        $guard = $this->guard(true);
        $cart = $this->makeCart($store, $guard);

        $first = $cart->add(11, 1, ['color' => 'red']);
        self::assertTrue($first['success'], $first['message'] ?? '');
        $guard->calls = [];

        $second = $cart->add(11, 2, ['color' => 'red']);
        self::assertTrue($second['success'], $second['message'] ?? '');
        self::assertCount(1, $guard->calls, 'add-to-existing delegates to change(), one check only');
        self::assertSame(3, $guard->calls[0]['requested']);
        self::assertSame(1, $store->countAll());
    }

    private function makeCart(OrderProductSqliteStore $store, CartInventoryGuard $guard): \MiniShop3\Controllers\Cart\Cart
    {
        $draft = new RecordingMsOrder([
            'id' => 42,
            'cart_cost' => 0,
            'delivery_cost' => 0,
            'cost' => 0,
            'weight' => 0,
        ]);
        $product = new SqliteDraftCartProduct([
            'id' => 11,
            'pagetitle' => 'Shirt',
            'price' => 25.0,
            'old_price' => 0,
            'weight' => 0.5,
            'class_key' => msProduct::class,
            'deleted' => 0,
            'published' => 1,
        ]);
        $cart = $this->makeSqliteDraftCart($store, $draft, $product, $guard);
        self::assertTrue($cart->initialize('web', 'tok-guard-wiring'));

        return $cart;
    }

    private function guard(bool $allowed): CartInventoryGuard
    {
        $modx = new modX();
        $inventory = new ProductStockInventory(new InMemoryInventoryStockStore());

        return new class ($modx, $inventory, $allowed) extends CartInventoryGuard {
            /** @var list<array<string, mixed>> */
            public array $calls = [];

            public function __construct(modX $modx, ProductStockInventory $inventory, private bool $allowed)
            {
                parent::__construct($modx, $inventory);
            }

            public function check(
                \MiniShop3\Model\msOrder $draft,
                array $cart,
                int $productId,
                string $productKey,
                int $requested,
                int $oldCount = 0,
            ): array {
                $this->calls[] = [
                    'product_id' => $productId,
                    'product_key' => $productKey,
                    'requested' => $requested,
                    'old_count' => $oldCount,
                ];

                return [
                    'allowed' => $this->allowed,
                    'count' => $requested,
                    'available' => 1.0,
                    'in_cart' => 0.0,
                    'product_id' => $productId,
                    'product_key' => $productKey,
                    'reason' => 'stock',
                    'message' => '',
                ];
            }
        };
    }
}
