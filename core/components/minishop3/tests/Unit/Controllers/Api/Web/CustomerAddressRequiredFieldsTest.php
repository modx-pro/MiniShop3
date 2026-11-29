<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Unit\Controllers\Api\Web;

use MiniShop3\Controllers\Api\Web\CustomerAddressController;
use MiniShop3\Model\msCustomer;
use MiniShop3\Model\msCustomerAddress;
use MiniShop3\Router\ApiErrorCode;
use MiniShop3\Router\HttpStatus;
use MiniShop3\Tests\Stubs\FakeMsCustomer;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

// A class-level double below extends modX, so the stub must be loaded at file
// load time rather than in setUp().
if (!class_exists(modX::class, false)) {
    require_once dirname(__DIR__, 4) . '/stubs/ModxStub.php';
}
// tests/stubs is lowercase; PSR-4 looks for tests/Stubs and fails on Linux CI.
require_once dirname(__DIR__, 4) . '/stubs/FakeMsCustomer.php';

final class CustomerAddressRequiredFieldsTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(modX::class, false)) {
            require_once dirname(__DIR__, 4) . '/stubs/ModxStub.php';
        }
    }

    public function testOnlyCityAndStreetAreRequired(): void
    {
        $controller = new TestableCustomerAddressController(new modX());

        self::assertSame([], $controller->missing([
            'name' => '',
            'city' => 'Москва',
            'street' => 'Ленина',
            'building' => '',
        ]), 'empty name and building are valid');

        self::assertSame([], $controller->missing([
            'city' => 'Москва',
            'street' => 'Ленина',
        ]), 'name may be omitted entirely');

        $missing = $controller->missing(['city' => '   ', 'street' => '']);
        self::assertArrayHasKey('city', $missing);
        self::assertArrayHasKey('street', $missing);
        self::assertArrayNotHasKey('name', $missing);
        self::assertArrayNotHasKey('building', $missing);

        $nonScalar = $controller->missing(['city' => ['Moscow'], 'street' => 'Ленина']);
        self::assertArrayHasKey('city', $nonScalar, 'arrays are not valid city values');
    }

    public function testCreateRejectsMissingCity(): void
    {
        $controller = (new TestableCustomerAddressController(new modX()))
            ->withRequest(['name' => 'Home', 'street' => 'Ленина']);

        $response = $controller->create();
        $data = $response->getData();

        self::assertSame(HttpStatus::UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertSame(ApiErrorCode::VALIDATION_FAILED, $data['error_code'] ?? null);
        self::assertArrayHasKey('city', $data['errors']);
        self::assertArrayNotHasKey('name', $data['errors']);
    }

    public function testUpdateRejectsClientSuppliedBlankStreet(): void
    {
        $modx = new AddressLookupModx();
        $modx->address = new FakeAddress([
            'id' => 7,
            'city' => 'Москва',
            'street' => 'Ленина',
            'building' => '1',
        ]);
        $controller = (new TestableCustomerAddressController($modx))
            ->withRequest(['street' => null]);

        $response = $controller->update(['id' => 7]);
        $data = $response->getData();

        self::assertSame(HttpStatus::UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertArrayHasKey('street', $data['errors']);
    }

    public function testUpdateAllowsPartialEditOfLegacyInvalidRow(): void
    {
        $modx = new AddressLookupModx();
        $modx->address = new FakeAddress([
            'id' => 7,
            'city' => '   ',
            'street' => 'Ленина',
            'comment' => 'old',
        ]);
        $controller = (new TestableCustomerAddressController($modx))
            ->withRequest(['comment' => 'new']);

        $response = $controller->update(['id' => 7]);

        self::assertSame(HttpStatus::OK, $response->getStatusCode());
        self::assertSame('new', $modx->address->get('comment'));
        self::assertSame('   ', $modx->address->get('city'), 'untouched legacy value is preserved');
    }

    public function testAddressFieldsAreTrimmedForStorageAndHash(): void
    {
        $controller = new TestableCustomerAddressController(new modX());

        self::assertSame(
            ['city' => 'Москва', 'street' => 'Ленина'],
            $controller->normalize(['city' => '  Москва ', 'street' => "\tЛенина\n"])
        );
        self::assertSame(
            $controller->hash(['city' => 'Москва', 'street' => 'Ленина']),
            $controller->hash(['city' => ' Москва ', 'street' => 'Ленина ']),
            'whitespace variants must not bypass dedup'
        );
    }
}

/** Exposes protected helpers and replaces the authorization/body sources. */
final class TestableCustomerAddressController extends CustomerAddressController
{
    private array $request = [];

    /** @param array<string, mixed> $data */
    public function withRequest(array $data): self
    {
        $this->request = $data;

        return $this;
    }

    protected function getAuthorizedCustomer(): ?msCustomer
    {
        return new FakeMsCustomer(['id' => 1]);
    }

    protected function getRequestData(): array
    {
        return $this->request;
    }

    /** @param array<string, mixed> $data */
    public function missing(array $data): array
    {
        return $this->missingRequiredFields($data);
    }

    /** @param array<string, mixed> $data */
    public function normalize(array $data): array
    {
        return $this->normalizeAddressFields($data);
    }

    /** @param array<string, mixed> $data */
    public function hash(array $data): string
    {
        return $this->generateAddressHash($data);
    }
}

/** modX double returning a controlled address row. */
final class AddressLookupModx extends modX
{
    public ?FakeAddress $address = null;

    /** @param mixed $className @param mixed $criteria @param mixed $cache */
    public function getObject($className, $criteria = null, $cache = null)
    {
        return $this->address;
    }
}

/** Minimal msCustomerAddress stand-in for update() tests. */
final class FakeAddress extends msCustomerAddress
{
    /** @param array<string, mixed> $fields */
    public function __construct(public array $fields = [])
    {
    }

    public function toArray(): array
    {
        return $this->fields;
    }

    public function get($key)
    {
        return $this->fields[$key] ?? null;
    }

    public function set($key, $value): void
    {
        $this->fields[$key] = $value;
    }

    public function save(): bool
    {
        return true;
    }
}
