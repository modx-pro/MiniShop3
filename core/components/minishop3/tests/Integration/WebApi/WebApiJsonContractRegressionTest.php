<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Integration\WebApi;

use MiniShop3\Router\HttpStatus;
use PHPUnit\Framework\Attributes\Group;
use MiniShop3\Tests\Integration\WebApi\Support\JourneyProductCatalog;

/**
 * #821: Web API regression barrier checks JSON contracts, not only status codes.
 *
 * Level: Integration/WebApi (Router + web.php + journey MODX stub).
 * Runs in the mandatory full `composer test` gate (WebApi suite).
 */
#[Group('regression')]
final class WebApiJsonContractRegressionTest extends WebApiTestCase
{
    public function testCatalogAndCartSuccessEnvelopesKeepRequiredFields(): void
    {
        $list = $this->dispatch('GET', '/api/v1/product/list', ['limit' => 10]);
        self::assertSame(HttpStatus::OK, $list['status']);
        self::assertTrue($list['success']);
        self::assertSame(['success', 'message', 'data'], array_keys($list['body']));
        self::assertIsArray($list['data']);
        self::assertArrayHasKey('total', $list['data']);
        self::assertArrayHasKey('results', $list['data']);
        $first = $list['data']['results'][0] ?? null;
        self::assertIsArray($first);
        foreach (['id', 'pagetitle', 'price'] as $field) {
            self::assertArrayHasKey($field, $first, "product list row must expose {$field}");
        }

        // Use an explicit token: the full suite runs other suites first and
        // auto-minted token state is not shared across test classes (#821).
        $this->modx->journeyTokens->putToken('contract-token', 0);
        $add = $this->dispatch('POST', '/api/v1/cart/add', [], [
            'id' => JourneyProductCatalog::FIXTURE_PRODUCT_ID,
            'count' => 2,
            'options' => ['color' => 'red'],
        ], [], 'contract-token');
        self::assertSame(HttpStatus::OK, $add['status'], $add['message']);
        self::assertTrue($add['success']);
        self::assertIsArray($add['data']);
        foreach (['cart', 'status', 'last_key'] as $field) {
            self::assertArrayHasKey($field, $add['data'], "cart/add must expose {$field}");
        }
        foreach (['total_count', 'total_cost', 'total_weight', 'total_positions'] as $field) {
            self::assertArrayHasKey($field, $add['data']['status'], "cart status must expose {$field}");
        }
    }

    public function testErrorEnvelopeIsMachineReadable(): void
    {
        $res = $this->dispatch('GET', '/api/v1/product/get/999999');

        self::assertSame(HttpStatus::NOT_FOUND, $res['status']);
        self::assertFalse($res['success']);
        self::assertSame('ms3_err_product_nf', $res['message']);
        self::assertArrayHasKey('code', $res['body']);
        self::assertSame(HttpStatus::NOT_FOUND, $res['body']['code']);
        self::assertArrayHasKey('errors', $res['body']);
        self::assertArrayHasKey('error_code', $res['body']);
        self::assertIsString($res['body']['error_code']);
    }

    public function testValidationErrorKeepsFieldMapShape(): void
    {
        $this->modx->journeyTokens->putToken('validation-token', 0);
        $res = $this->dispatch('POST', '/api/v1/cart/add', [], [
            'id' => JourneyProductCatalog::FIXTURE_PRODUCT_ID,
            'count' => 0,
        ], [], 'validation-token');

        self::assertSame(HttpStatus::BAD_REQUEST, $res['status']);
        self::assertFalse($res['success']);
        self::assertSame('ms3_cart_add_err_count', $res['message']);
        self::assertArrayHasKey('errors', $res['body']);
        self::assertArrayHasKey('error_code', $res['body']);
        self::assertIsString($res['body']['error_code']);
    }
}
