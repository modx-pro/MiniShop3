<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Integration\Cart;

use MiniShop3\Model\msProduct;
use MiniShop3\Tests\RecordingMsOrder;
use MiniShop3\Tests\Support\OrderProductSqliteStore;
use MiniShop3\Tests\Support\SqliteDraftCartHarnessTrait;
use MiniShop3\Tests\Support\SqliteDraftCartProduct;
use MODX\Revolution\modX;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * #821: behavioural regressions for cart lines keyed by options.
 *
 * Level: Integration (SQLite draft store, no MODX/MySQL install).
 */
#[Group('regression')]
final class CartOptionsRegressionTest extends TestCase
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

    public function testAddingSameOptionsTwiceMergesIntoOneLine(): void
    {
        $store = new OrderProductSqliteStore();
        $cart = $this->makeCart($store);

        $first = $cart->add(11, 2, ['color' => 'red']);
        self::assertTrue($first['success'], $first['message'] ?? '');
        $key = (string) $first['data']['last_key'];

        $second = $cart->add(11, 3, ['color' => 'red']);
        self::assertTrue($second['success'], $second['message'] ?? '');
        self::assertSame($key, (string) $second['data']['last_key']);
        self::assertSame(5, $second['data']['cart'][$key]['count']);
        self::assertSame(125.0, $second['data']['cart'][$key]['cost']);
        self::assertSame(1, $store->countAll());
        self::assertSame(5, $store->findOne(['order_id' => 42, 'product_key' => $key])['count']);
    }

    public function testDifferentOptionsCreateSeparateLinesAndCanBeChangedIndependently(): void
    {
        $store = new OrderProductSqliteStore();
        $cart = $this->makeCart($store);

        $red = $cart->add(11, 1, ['color' => 'red']);
        $blue = $cart->add(11, 2, ['color' => 'blue']);
        self::assertTrue($red['success'] && $blue['success']);
        $redKey = (string) $red['data']['last_key'];
        $blueKey = (string) $blue['data']['last_key'];
        self::assertNotSame($redKey, $blueKey);
        self::assertCount(2, $blue['data']['cart']);

        $changed = $cart->change($blueKey, 4);
        self::assertTrue($changed['success'], $changed['message'] ?? '');
        self::assertSame(4, $changed['data']['cart'][$blueKey]['count']);
        self::assertSame(1, $changed['data']['cart'][$redKey]['count']);
        self::assertSame(125.0, $changed['data']['status']['total_cost']);

        $recolor = $cart->changeOption($redKey, ['color' => 'green']);
        self::assertTrue($recolor['success'], $recolor['message'] ?? '');
        self::assertSame('green', $recolor['data']['cart'][$recolor['data']['last_key']]['options']['color']);
    }

    public function testRemoveLeavesOtherLineAndCleanEmptiesTheDraft(): void
    {
        $store = new OrderProductSqliteStore();
        $cart = $this->makeCart($store);

        $red = $cart->add(11, 1, ['color' => 'red']);
        $blue = $cart->add(11, 2, ['color' => 'blue']);
        $redKey = (string) $red['data']['last_key'];
        $blueKey = (string) $blue['data']['last_key'];

        $removed = $cart->remove($redKey);
        self::assertTrue($removed['success'], $removed['message'] ?? '');
        self::assertArrayNotHasKey($redKey, $removed['data']['cart']);
        self::assertArrayHasKey($blueKey, $removed['data']['cart']);
        self::assertSame(1, $store->countAll());

        $cleaned = $cart->clean();
        self::assertTrue($cleaned['success'], $cleaned['message'] ?? '');
        self::assertArrayHasKey('cart', $cleaned['data'] ?? []);
        self::assertSame([], $cleaned['data']['cart']);
        self::assertSame(0, $store->countAll());
        self::assertSame(0, $cleaned['data']['status']['total_count'] ?? null);
    }

    private function makeCart(OrderProductSqliteStore $store): \MiniShop3\Controllers\Cart\Cart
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
        $cart = $this->makeSqliteDraftCart($store, $draft, $product);
        self::assertTrue($cart->initialize('web', 'tok-options-regression'));

        return $cart;
    }
}
