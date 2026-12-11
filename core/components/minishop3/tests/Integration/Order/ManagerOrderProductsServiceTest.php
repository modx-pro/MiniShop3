<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Integration\Order;

use MiniShop3\Model\msOrder;
use MiniShop3\Model\msOrderProduct;
use MiniShop3\Model\msOrderStatus;
use MiniShop3\Model\msProduct;
use MiniShop3\Model\msProductData;
use MiniShop3\Router\HttpStatus;
use MiniShop3\Services\Cart\CartItemManager;
use MiniShop3\Services\Order\ManagerOrderProductsService;
use MiniShop3\Services\Order\OrderLogService;
use MiniShop3\Services\Order\OrderService;
use MiniShop3\Tests\RecordingMsOrder;
use MiniShop3\Utils\Utils;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

if (!class_exists(modX::class, false)) {
    require_once dirname(__DIR__, 2) . '/stubs/ModxStub.php';
}

/**
 * Level-2: ManagerOrderProductsService parameter contract (#940).
 *
 * `product_id` means the msProduct id in addProduct(), but the msOrderProduct
 * line id in updateProduct()/deleteProduct() — where the canonical parameter
 * name is `order_product_id` and `product_id` stays as a deprecated alias.
 */
final class ManagerOrderProductsServiceTest extends TestCase
{
    /** @var array{orders: array<int, RecordingMsOrder>, lines: array<int, FakeOrderLine>, products: array<int, object>, productData: array<int, object>, next_line_id: int} */
    private array $world;

    private ManagerOrderProductsService $service;

    /** @var list<array{order_id: int, action: string, data: array}> */
    private array $logEntries = [];

    /** @var list<array{name: string, params: array}> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->logEntries = [];
        $this->events = [];

        $order = new RecordingMsOrder([
            'id' => 1,
            'status_id' => 2,
            'cart_cost' => 0,
            'delivery_cost' => 10,
            'cost' => 10,
            'weight' => 0,
        ]);
        $otherOrder = new RecordingMsOrder([
            'id' => 2,
            'status_id' => 2,
            'cart_cost' => 0,
            'delivery_cost' => 0,
            'cost' => 0,
            'weight' => 0,
        ]);

        $line10 = new FakeOrderLine([
            'id' => 10, 'order_id' => 1, 'product_id' => 5, 'product_key' => '5:a',
            'name' => 'Widget', 'count' => 1, 'price' => 100, 'weight' => 2, 'cost' => 100,
        ]);
        $line11 = new FakeOrderLine([
            'id' => 11, 'order_id' => 1, 'product_id' => 6, 'product_key' => '6:a',
            'name' => 'Gadget', 'count' => 2, 'price' => 50, 'weight' => 1, 'cost' => 100,
        ]);

        $this->world = [
            'orders' => [1 => $order, 2 => $otherOrder],
            'lines' => [10 => $line10, 11 => $line11],
            'products' => [
                5 => new FakeProduct(['id' => 5, 'pagetitle' => 'Widget']),
                6 => new FakeProduct(['id' => 6, 'pagetitle' => 'Gadget']),
            ],
            'productData' => [
                5 => new FakeProductData(['id' => 5, 'price' => 100, 'weight' => 2]),
            ],
            'next_line_id' => 12,
        ];

        $line10->attach($this->world);
        $line11->attach($this->world);

        $modx = $this->makeModx();

        $utils = new class ($this->events) extends Utils {
            /** @param list<array{name: string, params: array}> $events */
            public function __construct(private array &$events)
            {
            }

            public function invokeEvent($eventName, array $params = [], $glue = '<br/>')
            {
                $this->events[] = ['name' => (string) $eventName, 'params' => $params];

                return ['success' => true, 'message' => '', 'data' => $params];
            }
        };

        $orderLog = new class ($this->logEntries) extends OrderLogService {
            /** @param list<array{order_id: int, action: string, data: array}> $entries */
            public function __construct(private array &$entries)
            {
            }

            public function addEntry(int $orderId, string $action, array $data, bool $visible = true): bool
            {
                $this->entries[] = ['order_id' => $orderId, 'action' => $action, 'data' => $data];

                return true;
            }
        };

        $cartItemManager = new class extends CartItemManager {
            public function __construct()
            {
            }

            public function generateProductKey(array $product, array $options = []): string
            {
                return (string) ($product['id'] ?? 0) . ':' . md5((string) json_encode($options));
            }
        };

        $this->service = new ManagerOrderProductsService($modx, $orderLog, $utils, null, $cartItemManager);
    }

    public function testUpdateProductRequiresOrderProductId(): void
    {
        $result = $this->service->updateProduct(['id' => 1, 'count' => 3]);

        self::assertFalse($result['success']);
        self::assertSame(HttpStatus::BAD_REQUEST, $result['status']);
        self::assertSame('Order ID and Order Product ID are required', $result['message']);
    }

    public function testUpdateProductResolvesLineByOrderProductId(): void
    {
        $result = $this->service->updateProduct(['id' => 1, 'order_product_id' => 10, 'count' => 3]);

        self::assertTrue($result['success'], $result['message']);
        self::assertSame(3, $this->world['lines'][10]->get('count'));
        self::assertSame(300.0, (float) $this->world['lines'][10]->get('cost'));
        self::assertTrue($this->world['lines'][10]->saved, 'Line must be persisted via save()');
        self::assertSame(2, $this->world['lines'][11]->get('count'), 'Other line must stay untouched');
        self::assertSame('upd', $this->eventParam('msOnBeforeUpdateOrderProduct', 'mode'));
        self::assertSame('update', $this->logEntries[0]['data']['operation'] ?? null);
        self::assertSame(5, (int) ($this->logEntries[0]['data']['product_id'] ?? 0));
    }

    public function testUpdateProductAcceptsStringIdentifiersFromRoute(): void
    {
        $result = $this->service->updateProduct(['id' => '1', 'order_product_id' => '10', 'count' => 4]);

        self::assertTrue($result['success'], $result['message']);
        self::assertSame(4, $this->world['lines'][10]->get('count'));
    }

    public function testUpdateProductWithExplicitZeroCanonicalIdDoesNotFallBackToAlias(): void
    {
        $result = $this->service->updateProduct(['id' => 1, 'order_product_id' => 0, 'product_id' => 11, 'count' => 5]);

        self::assertFalse($result['success']);
        self::assertSame(HttpStatus::BAD_REQUEST, $result['status']);
        self::assertSame(2, $this->world['lines'][11]->get('count'), 'Alias target must stay untouched on explicit zero');
    }

    public function testUpdateProductWithoutUpdatableFieldsReturns400(): void
    {
        $result = $this->service->updateProduct(['id' => 1, 'order_product_id' => 10]);

        self::assertFalse($result['success']);
        self::assertSame(HttpStatus::BAD_REQUEST, $result['status']);
        self::assertSame('No fields to update', $result['message']);

        $nullCount = $this->service->updateProduct(['id' => 1, 'order_product_id' => 10, 'count' => null]);
        self::assertFalse($nullCount['success']);
        self::assertSame('No fields to update', $nullCount['message']);
    }

    public function testUpdateProductAcceptsDeprecatedProductIdAlias(): void
    {
        $result = $this->service->updateProduct(['id' => 1, 'product_id' => 11, 'price' => 75]);

        self::assertTrue($result['success'], $result['message']);
        self::assertSame(75.0, (float) $this->world['lines'][11]->get('price'));
    }

    public function testUpdateProductPrefersOrderProductIdOverAlias(): void
    {
        $result = $this->service->updateProduct([
            'id' => 1,
            'order_product_id' => 10,
            'product_id' => 11,
            'count' => 9,
        ]);

        self::assertTrue($result['success'], $result['message']);
        self::assertSame(9, $this->world['lines'][10]->get('count'));
        self::assertSame(2, $this->world['lines'][11]->get('count'), 'Alias target must stay untouched');
    }

    public function testUpdateProductReturns404ForCrossOrderLine(): void
    {
        $result = $this->service->updateProduct(['id' => 2, 'order_product_id' => 10, 'count' => 9]);

        self::assertFalse($result['success']);
        self::assertSame(HttpStatus::NOT_FOUND, $result['status']);
        self::assertSame('Order product not found', $result['message']);
    }

    public function testDeleteProductRequiresOrderProductId(): void
    {
        $result = $this->service->deleteProduct(['id' => 1]);

        self::assertFalse($result['success']);
        self::assertSame(HttpStatus::BAD_REQUEST, $result['status']);
        self::assertSame('Order ID and Order Product ID are required', $result['message']);
    }

    public function testDeleteProductResolvesLineByOrderProductId(): void
    {
        $result = $this->service->deleteProduct(['id' => 1, 'order_product_id' => 10]);

        self::assertTrue($result['success'], $result['message']);
        self::assertArrayNotHasKey(10, $this->world['lines']);
        self::assertArrayHasKey(11, $this->world['lines']);
        self::assertSame('remove', $this->logEntries[0]['data']['operation'] ?? null);
        self::assertContains('msOnBeforeRemoveOrderProduct', array_column($this->events, 'name'));
    }

    public function testDeleteProductPrefersOrderProductIdOverAlias(): void
    {
        $result = $this->service->deleteProduct(['id' => 1, 'order_product_id' => 11, 'product_id' => 10]);

        self::assertTrue($result['success'], $result['message']);
        self::assertArrayNotHasKey(11, $this->world['lines']);
        self::assertArrayHasKey(10, $this->world['lines'], 'Alias target must stay untouched');
    }

    public function testDeleteProductReturns404ForCrossOrderLine(): void
    {
        $result = $this->service->deleteProduct(['id' => 2, 'order_product_id' => 10]);

        self::assertFalse($result['success']);
        self::assertSame(HttpStatus::NOT_FOUND, $result['status']);
        self::assertSame('Order product not found', $result['message']);
        self::assertArrayHasKey(10, $this->world['lines']);
    }

    public function testDeleteProductAcceptsDeprecatedProductIdAlias(): void
    {
        $result = $this->service->deleteProduct(['id' => 1, 'product_id' => 11]);

        self::assertTrue($result['success'], $result['message']);
        self::assertArrayNotHasKey(11, $this->world['lines']);
    }

    public function testDeleteProductRefusesToRemoveLastLine(): void
    {
        unset($this->world['lines'][10]);

        $result = $this->service->deleteProduct(['id' => 1, 'order_product_id' => 11]);

        self::assertFalse($result['success']);
        self::assertSame(HttpStatus::BAD_REQUEST, $result['status']);
        self::assertSame('Cannot delete the last product from order', $result['message']);
        self::assertArrayHasKey(11, $this->world['lines']);
    }

    public function testAddProductRequiresMsProductId(): void
    {
        $missing = $this->service->addProduct(['id' => 1]);
        self::assertFalse($missing['success']);
        self::assertSame('Product ID is required', $missing['message']);

        // order_product_id is the line parameter; addProduct must not accept it as a product reference.
        $wrongName = $this->service->addProduct(['id' => 1, 'order_product_id' => 5]);
        self::assertFalse($wrongName['success']);
        self::assertSame('Product ID is required', $wrongName['message']);
    }

    public function testAddProductReturns404ForUnknownProduct(): void
    {
        $result = $this->service->addProduct(['id' => 1, 'product_id' => 999]);

        self::assertFalse($result['success']);
        self::assertSame(HttpStatus::NOT_FOUND, $result['status']);
        self::assertSame('Product not found', $result['message']);
    }

    public function testAddProductReturns404ForUnknownOrder(): void
    {
        $result = $this->service->addProduct(['id' => 999, 'product_id' => 5]);

        self::assertFalse($result['success']);
        self::assertSame(HttpStatus::NOT_FOUND, $result['status']);
        self::assertSame('Order not found', $result['message']);
    }

    public function testAddProductCreatesLineForMsProduct(): void
    {
        $result = $this->service->addProduct(['id' => 1, 'product_id' => 5, 'count' => 2]);

        self::assertTrue($result['success'], $result['message']);
        self::assertSame(5, (int) ($result['data']['product_id'] ?? 0));
        self::assertSame('Widget', $result['data']['pagetitle'] ?? null);

        $created = null;
        foreach ($this->world['lines'] as $line) {
            if ((int) $line->get('product_id') === 5 && (int) $line->get('id') >= 12) {
                $created = $line;
            }
        }
        self::assertNotNull($created, 'A new order line must be persisted');
        self::assertSame(1, (int) $created->get('order_id'));
        self::assertSame(100.0, (float) $created->get('price'), 'Price comes from msProductData');
        self::assertSame(200.0, (float) $created->get('cost'));
        self::assertSame('new', $this->eventParam('msOnBeforeCreateOrderProduct', 'mode'));
    }

    private function eventParam(string $eventName, string $key): mixed
    {
        foreach ($this->events as $event) {
            if ($event['name'] === $eventName) {
                return $event['params'][$key] ?? null;
            }
        }

        return null;
    }

    private function makeModx(): modX
    {
        $world = &$this->world;
        $orderService = new OrderService(new modX());

        $modx = new class ($world, $orderService) extends modX {
            /**
             * @param array<string, mixed> $world
             */
            public function __construct(public array &$world, private OrderService $orderService)
            {
                parent::__construct();
                $this->services = new class ($orderService) {
                    public function __construct(private OrderService $orderService)
                    {
                    }

                    public function has(string $key): bool
                    {
                        return $key === 'ms3_order_service';
                    }

                    public function get(string $key): mixed
                    {
                        return $key === 'ms3_order_service' ? $this->orderService : null;
                    }
                };
            }

            public function getObject($className, $criteria = null, $cacheFlag = true)
            {
                if ($className === msOrderProduct::class && is_array($criteria)) {
                    foreach ($this->world['lines'] as $line) {
                        // Criteria keys absent from the query act as wildcards, like in xPDO.
                        $matchesId = !array_key_exists('id', $criteria)
                            || (int) $line->get('id') === (int) $criteria['id'];
                        $matchesOrder = !array_key_exists('order_id', $criteria)
                            || (int) $line->get('order_id') === (int) $criteria['order_id'];
                        if ($matchesId && $matchesOrder) {
                            return $line;
                        }
                    }

                    return null;
                }

                if ($className === msOrder::class) {
                    return $this->world['orders'][(int) $criteria] ?? null;
                }

                if ($className === msOrderStatus::class) {
                    return null;
                }

                if ($className === msProduct::class) {
                    return $this->world['products'][(int) $criteria] ?? null;
                }

                if ($className === msProductData::class) {
                    return $this->world['productData'][(int) $criteria] ?? null;
                }

                return null;
            }

            public function getCount($className, $criteria = null)
            {
                if ($className === msOrderProduct::class && is_array($criteria)) {
                    $count = 0;
                    foreach ($this->world['lines'] as $line) {
                        if ((int) $line->get('order_id') === (int) ($criteria['order_id'] ?? 0)) {
                            $count++;
                        }
                    }

                    return $count;
                }

                return 0;
            }

            public function getIterator($className, $criteria = null, $cacheFlag = true)
            {
                if ($className === msOrderProduct::class && is_array($criteria)) {
                    $lines = [];
                    foreach ($this->world['lines'] as $line) {
                        if ((int) $line->get('order_id') === (int) ($criteria['order_id'] ?? 0)) {
                            $lines[] = $line;
                        }
                    }

                    return new \ArrayIterator($lines);
                }

                return new \ArrayIterator([]);
            }

            public function newObject($className, $fields = [])
            {
                if ($className === msOrderProduct::class) {
                    $line = new FakeOrderLine(is_array($fields) ? $fields : []);
                    $line->attach($this->world);

                    return $line;
                }

                return parent::newObject($className, $fields);
            }
        };

        return $modx;
    }
}

/**
 * Mutable msOrderProduct line for Level-2 manager order product tests.
 */
final class FakeOrderLine extends msOrderProduct
{
    /** @var array<string, mixed>|null */
    private ?array $world = null;

    public bool $saved = false;

    /**
     * @param array<string, mixed> $fields
     */
    public function __construct(private array $fields = [])
    {
    }

    /**
     * @param array<string, mixed> $world
     */
    public function attach(array &$world): void
    {
        $this->world = &$world;
    }

    public function get($key, $format = null, $formatTemplate = null)
    {
        return $this->fields[$key] ?? null;
    }

    public function set($key, $value)
    {
        $this->fields[$key] = $value;

        return true;
    }

    public function save($cacheFlag = null)
    {
        $this->saved = true;
        if ($this->world !== null && empty($this->fields['id'])) {
            $this->fields['id'] = $this->world['next_line_id']++;
            $this->world['lines'][$this->fields['id']] = $this;
        }

        return true;
    }

    public function remove($cacheFlag = null)
    {
        if ($this->world !== null && !empty($this->fields['id'])) {
            unset($this->world['lines'][(int) $this->fields['id']]);
        }

        return true;
    }

    public function toArray($keyPrefix = '', $raw = false, $excludeEmpty = false, $includeAll = true)
    {
        return $this->fields;
    }
}

/**
 * Minimal msProduct stand-in.
 */
final class FakeProduct extends msProduct
{
    /**
     * @param array<string, mixed> $fields
     */
    public function __construct(private array $fields = [])
    {
    }

    public function get($key, $format = null, $formatTemplate = null)
    {
        return $this->fields[$key] ?? null;
    }

    public function toArray($keyPrefix = '', $raw = false, $excludeEmpty = false, $includeAll = true)
    {
        return $this->fields;
    }
}

/**
 * Minimal msProductData stand-in.
 */
final class FakeProductData extends msProductData
{
    /**
     * @param array<string, mixed> $fields
     */
    public function __construct(private array $fields = [])
    {
    }

    public function get($key, $format = null, $formatTemplate = null)
    {
        return $this->fields[$key] ?? null;
    }
}
