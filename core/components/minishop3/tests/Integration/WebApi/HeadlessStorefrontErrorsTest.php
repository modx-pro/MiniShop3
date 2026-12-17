<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Integration\WebApi;

use MiniShop3\Router\HttpStatus;
use MiniShop3\Tests\Integration\WebApi\Support\JourneyBrokenTokenMint;
use MiniShop3\Tests\Integration\WebApi\Support\JourneyOrder;
use MiniShop3\Tests\Integration\WebApi\Support\JourneyProductCatalog;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Error / auth edge cases for headless Web API journey (#574).
 */
final class HeadlessStorefrontErrorsTest extends WebApiTestCase
{
    public function testProductGetUnknownIdReturns404Envelope(): void
    {
        $res = $this->dispatch('GET', '/api/v1/product/get/999999');
        $this->assertApiError($res, HttpStatus::NOT_FOUND, 'ms3_err_product_nf');
    }

    public function testProductGetWithoutLookupParamsReturns400(): void
    {
        $res = $this->dispatch('GET', '/api/v1/product/get');
        $this->assertApiError($res, HttpStatus::BAD_REQUEST, 'ms3_err_catalog_lookup_required');
    }

    #[DataProvider('invalidCatalogContextRoutes')]
    public function testInvalidCatalogContextReturnsSameErrorKey(string $route, array $query): void
    {
        $res = $this->dispatch('GET', $route, $query);
        $this->assertApiError($res, HttpStatus::BAD_REQUEST, 'ms3_err_catalog_context_invalid');
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function invalidCatalogContextRoutes(): iterable
    {
        // "bad" in #705 means an invalid key; charset/mgr rules live in CatalogQuery (#665).
        yield 'product get by id' => ['/api/v1/product/get/1', ['context' => 'mgr']];
        yield 'product get by alias' => ['/api/v1/product/get', ['alias' => 'x', 'context' => 'mgr']];
        yield 'category get by id' => ['/api/v1/category/get/1', ['context' => 'mgr']];
        yield 'category get by alias' => ['/api/v1/category/get', ['alias' => 'x', 'context' => 'mgr']];
    }

    public function testInvalidBearerReturns401(): void
    {
        $res = $this->dispatch(
            'GET',
            '/api/v1/cart/get',
            [],
            [],
            [],
            'definitely-invalid-token'
        );
        $this->assertApiError($res, HttpStatus::UNAUTHORIZED, 'ms3_err_token_invalid');
    }

    public function testExpiredBearerReturns401(): void
    {
        $this->modx->journeyTokens->putToken(
            'expired-token',
            0,
            date('Y-m-d H:i:s', time() - 60)
        );

        $res = $this->dispatch('GET', '/api/v1/cart/get', [], [], [], 'expired-token');
        $this->assertApiError($res, HttpStatus::UNAUTHORIZED, 'ms3_err_token_expired');
    }

    public function testChangeOptionEmptyOptionsReturns400(): void
    {
        $add = $this->dispatch('POST', '/api/v1/cart/add', [], [
            'id' => JourneyProductCatalog::FIXTURE_PRODUCT_ID,
            'count' => 1,
            'options' => ['size' => 'M'],
        ]);
        $token = $this->lastMs3Token();
        $key = (string) ($add['data']['last_key'] ?? '');

        $res = $this->dispatch(
            'POST',
            '/api/v1/cart/change-option',
            [],
            ['product_key' => $key, 'options' => []],
            [],
            $token
        );
        $this->assertApiError($res, HttpStatus::BAD_REQUEST, 'ms3_cart_change_options_error');
    }

#[DataProvider('cartAddOptionsJsonStringCases')]
    public function testCartAddOptionsJsonString(string $options, array $expectedOptions): void
    {
        $res = $this->dispatch('POST', '/api/v1/cart/add', [], [
            'id' => JourneyProductCatalog::FIXTURE_PRODUCT_ID,
            'count' => 1,
            'options' => $options,
        ]);

        self::assertSame(HttpStatus::OK, $res['status'], $res['message']);
        self::assertTrue($res['success']);

        $key = (string) ($res['data']['last_key'] ?? '');
        self::assertNotSame('', $key);
        $item = $res['data']['cart'][$key] ?? null;
        self::assertIsArray($item);
        self::assertSame($expectedOptions, $item['options'] ?? null);
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function cartAddOptionsJsonStringCases(): iterable
    {
        yield 'empty array' => ['[]', []];
        yield 'empty object' => ['{}', []];
        yield 'object' => ['{"color":"red"}', ['color' => 'red']];
        yield 'invalid json' => ['{bad', []];
    }

    public function testCartAddOptionsInvalidTypeReturns400(): void
    {
        $token = $this->modx->journeyTokens->generateCustomerToken()['token'];
        $this->modx->journeyTokens->putToken($token, 0);

        $res = $this->dispatch(
            'POST',
            '/api/v1/cart/add',
            [],
            [
                'id' => JourneyProductCatalog::FIXTURE_PRODUCT_ID,
                'count' => 1,
                'options' => 1,
            ],
            [],
            $token
        );
        $this->assertApiError($res, HttpStatus::BAD_REQUEST, 'ms3_err_cart_options');
    }

    public function testChangeOptionJsonStringOptionsReturns200(): void
    {
        $add = $this->dispatch('POST', '/api/v1/cart/add', [], [
            'id' => JourneyProductCatalog::FIXTURE_PRODUCT_ID,
            'count' => 1,
            'options' => ['size' => 'M'],
        ]);
        $token = $this->lastMs3Token();
        $key = (string) ($add['data']['last_key'] ?? '');

        $res = $this->dispatch(
            'POST',
            '/api/v1/cart/change-option',
            [],
            ['product_key' => $key, 'options' => '{"size":"L"}'],
            [],
            $token
        );

        self::assertSame(HttpStatus::OK, $res['status']);
        self::assertTrue($res['success']);
        $newKey = (string) ($res['data']['last_key'] ?? $key);
        self::assertSame('L', $res['data']['cart'][$newKey]['options']['size'] ?? null);
    }

    public function testChangeOptionInvalidOptionsTypeReturns400(): void
    {
        $add = $this->dispatch('POST', '/api/v1/cart/add', [], [
            'id' => JourneyProductCatalog::FIXTURE_PRODUCT_ID,
            'count' => 1,
            'options' => ['size' => 'M'],
        ]);
        $token = $this->lastMs3Token();
        $key = (string) ($add['data']['last_key'] ?? '');

        $res = $this->dispatch(
            'POST',
            '/api/v1/cart/change-option',
            [],
            ['product_key' => $key, 'options' => 42],
            [],
            $token
        );
        $this->assertApiError($res, HttpStatus::BAD_REQUEST, 'ms3_err_cart_options');
    }

    public function testCartOptionsErrorLexiconExistsInEnAndRu(): void
    {
        $lexiconRoot = dirname(__DIR__, 2) . '/../lexicon';
        foreach (['en', 'ru'] as $lang) {
            foreach (['default', 'cart'] as $topic) {
                $path = $lexiconRoot . "/{$lang}/{$topic}.inc.php";
                self::assertFileExists($path);
                $contents = file_get_contents($path);
                self::assertIsString($contents);
                self::assertStringContainsString("'ms3_err_cart_options'", $contents, $path);
            }
        }
    }

    public function testSubmitEmptyCartReturnsBusinessError(): void
    {
        $token = $this->modx->journeyTokens->generateCustomerToken()['token'];
        $this->modx->journeyTokens->putToken($token, 42);

        $res = $this->dispatch(
            'POST',
            '/api/v1/order/submit',
            [],
            ['data' => []],
            [],
            $token
        );
        $this->assertApiError($res, HttpStatus::BAD_REQUEST, 'ms3_err_cart_empty');
    }

    public function testPaymentNotLinkedToDeliveryReturnsBusinessError(): void
    {
        $this->dispatch('POST', '/api/v1/cart/add', [], [
            'id' => JourneyProductCatalog::FIXTURE_PRODUCT_ID,
            'count' => 1,
        ]);
        $token = $this->lastMs3Token();

        $this->dispatch(
            'POST',
            '/api/v1/order/set',
            [],
            ['fields' => ['delivery_id' => JourneyOrder::FIXTURE_DELIVERY_ID]],
            [],
            $token
        );

        $res = $this->dispatch(
            'POST',
            '/api/v1/order/set',
            [],
            ['fields' => ['payment_id' => JourneyOrder::UNLINKED_PAYMENT_ID]],
            [],
            $token
        );
        $this->assertApiError($res, HttpStatus::BAD_REQUEST, 'ms3_err_payment_not_linked');
    }

    public function testRateLimitWinsOverMintAndTokenRejection(): void
    {
        $this->modx->setOptions(['ms3_rate_limit_max_attempts' => 0]);
        $this->router = $this->buildRouter($this->modx);

        // No token: TokenMiddleware would mint, but the limiter must win.
        $res = $this->dispatch('POST', '/api/v1/cart/add', [], [
            'id' => JourneyProductCatalog::FIXTURE_PRODUCT_ID,
            'count' => 1,
        ]);
        $this->assertApiError($res, HttpStatus::TOO_MANY_REQUESTS, 'ms3_err_rate_limit');
        self::assertSame('', $this->lastMs3Token());

        // Invalid token: the deferred 401 must also lose to the limiter.
        $res = $this->dispatch('GET', '/api/v1/cart/get', [], [], [], 'garbage-token');
        $this->assertApiError($res, HttpStatus::TOO_MANY_REQUESTS, 'ms3_err_rate_limit');
    }

    public function testCustomerOrdersAsGuestReturns401(): void
    {
        $token = $this->modx->journeyTokens->generateCustomerToken()['token'];

        $res = $this->dispatch('GET', '/api/v1/customer/orders', [], [], [], $token);
        $this->assertApiError($res, HttpStatus::UNAUTHORIZED, 'ms3_customer_order_err_unauthorized');
    }

    public function testCartWithoutTokenAndFailedAutoMintReturns500(): void
    {
        $this->modx->setTokenService(new JourneyBrokenTokenMint());
        $this->router = $this->buildRouter($this->modx);

        $res = $this->dispatch('GET', '/api/v1/cart/get');
        // #583: mint failure is an internal fault (cannot issue guest session), not auth rejection.
        $this->assertApiError($res, HttpStatus::INTERNAL_SERVER_ERROR, 'ms3_customer_err_token_create');
    }
}
