<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Unit;

use MiniShop3\Controllers\Api\Manager\OrderShipmentController;
use MiniShop3\Model\msOrder;
use MiniShop3\ServiceRegistryFactories;
use MiniShop3\Services\Order\OrderStatusService;
use MiniShop3\Services\Shipment\ShipmentLifecycleService;
use MiniShop3\Services\Shipment\ShipmentStatus;
use MiniShop3\Tests\Stubs\StubMsOrder;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

/**
 * xPDO connects lazily; resolving a PDO-backed service must force the
 * connection instead of reading a possibly null $modx->pdo (#990).
 */
final class ServiceRegistryFactoriesPdoTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(modX::class, false)) {
            require_once dirname(__DIR__) . '/stubs/ModxStub.php';
        }
        require_once dirname(__DIR__) . '/stubs/StubMsOrder.php';
    }

    public function testFactoryConnectsLazily(): void
    {
        $modx = $this->lazyModx();

        $this->resolve($modx);

        self::assertSame(1, $modx->connectCalls);
        self::assertInstanceOf(\PDO::class, $modx->pdo);
    }

    public function testFactoryKeepsAnOpenConnection(): void
    {
        $modx = $this->lazyModx();
        $modx->pdo = new \PDO('sqlite::memory:');

        $this->resolve($modx);

        self::assertSame(0, $modx->connectCalls, 'an open connection must not be reopened');
    }

    public function testFactoryReportsUnavailableConnection(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ms3_shipment_lifecycle requires MODX PDO');

        $this->resolve($this->unconnectableModx());
    }

    public function testManagerRouteReadsShipmentThroughLazyPdo(): void
    {
        $data = (new OrderShipmentController($this->managerModx()))->get(['id' => 10]);

        self::assertTrue($data['success'] ?? false);
        self::assertNull($data['data']['shipment'] ?? null);
        self::assertSame(ShipmentStatus::all(), $data['data']['statuses'] ?? null);
    }

    public function testManagerRoutePersistsShipmentThroughLazyPdo(): void
    {
        $modx = $this->managerModx();

        $saved = (new OrderShipmentController($modx))->save(['id' => 10, 'tracking_number' => 'TRACK-LAZY']);
        self::assertTrue($saved['success'] ?? false);
        self::assertSame('TRACK-LAZY', $saved['data']['shipment']['tracking_number'] ?? null);

        $read = (new OrderShipmentController($modx))->get(['id' => 10]);
        self::assertSame('TRACK-LAZY', $read['data']['shipment']['tracking_number'] ?? null);
    }

    private function resolve(LazyPdoModx $modx): ShipmentLifecycleService
    {
        $factory = ServiceRegistryFactories::map()['ms3_shipment_lifecycle'];
        $lifecycle = $factory($modx, $this->services(), ShipmentLifecycleService::class);

        self::assertInstanceOf(ShipmentLifecycleService::class, $lifecycle);

        return $lifecycle;
    }

    private function lazyModx(): LazyPdoModx
    {
        return new LazyPdoModx();
    }

    private function unconnectableModx(): LazyPdoModx
    {
        return new LazyPdoModx(false);
    }

    /**
     * modX wired like a manager request: the lifecycle is resolved by the real
     * factory through the service container, and the order is already loaded.
     */
    private function managerModx(): LazyPdoModx
    {
        $modx = $this->lazyModx();
        $modx->order = new StubMsOrder(['id' => 10, 'delivery_id' => 7, 'status_id' => 3]);
        $factory = \Closure::fromCallable(ServiceRegistryFactories::map()['ms3_shipment_lifecycle']);
        $orderStatus = $this->createStub(OrderStatusService::class);

        $modx->services = new class ($modx, $factory, $orderStatus) {
            private ?ShipmentLifecycleService $lifecycle = null;

            public function __construct(
                private readonly LazyPdoModx $modx,
                private readonly \Closure $factory,
                private readonly OrderStatusService $orderStatus,
            ) {
            }

            public function has(string $key): bool
            {
                return in_array($key, ['ms3_shipment_lifecycle', 'ms3_order_status'], true);
            }

            public function get(string $key): mixed
            {
                return match ($key) {
                    'ms3_shipment_lifecycle' => $this->lifecycle ??= ($this->factory)(
                        $this->modx,
                        $this,
                        ShipmentLifecycleService::class
                    ),
                    'ms3_order_status' => $this->orderStatus,
                    default => null,
                };
            }
        };

        return $modx;
    }

    private function services(): object
    {
        $orderStatus = $this->createStub(OrderStatusService::class);

        return new class ($orderStatus) {
            public function __construct(private readonly OrderStatusService $orderStatus)
            {
            }

            public function get(string $key): mixed
            {
                return $key === 'ms3_order_status' ? $this->orderStatus : null;
            }
        };
    }
}

/**
 * modX with a lazy PDO connection and an optional shipment table schema.
 */
final class LazyPdoModx extends modX
{
    public int $connectCalls = 0;

    /** @var \PDO|null */
    public $pdo = null;

    public ?msOrder $order = null;

    public function __construct(private readonly bool $connectable = true)
    {
        parent::__construct();
    }

    public function connect($driverOptions = [], array $options = [])
    {
        $this->connectCalls++;
        if ($this->connectable && !$this->pdo instanceof \PDO) {
            $this->pdo = new \PDO('sqlite::memory:');
            $this->createShipmentTables($this->pdo);
        }

        return $this->pdo instanceof \PDO;
    }

    public function getObject($className, $criteria = null)
    {
        if ($className !== msOrder::class || $this->order === null) {
            return null;
        }
        $id = is_array($criteria) ? (int) ($criteria['id'] ?? 0) : (int) $criteria;

        return $id === (int) $this->order->get('id') ? $this->order : null;
    }

    private function createShipmentTables(\PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE ms3_shipments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            order_id INTEGER NOT NULL UNIQUE,
            delivery_id INTEGER NOT NULL,
            status TEXT NOT NULL,
            provider TEXT NULL,
            external_id TEXT NULL,
            carrier TEXT NULL,
            tracking_number TEXT NULL,
            shipped_at INTEGER NULL,
            delivered_at INTEGER NULL,
            last_event_id TEXT NULL,
            meta TEXT NULL,
            createdon INTEGER NOT NULL,
            updatedon INTEGER NOT NULL
        )');
        $pdo->exec('CREATE TABLE ms3_shipment_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            shipment_id INTEGER NOT NULL,
            provider_event_id TEXT NOT NULL,
            createdon INTEGER NOT NULL,
            UNIQUE (shipment_id, provider_event_id)
        )');
    }
}
