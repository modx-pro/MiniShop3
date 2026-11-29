<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Integration\WebApi;

use MiniShop3\Router\HttpStatus;
use MiniShop3\Tests\Integration\WebApi\Support\JourneyOrder;
use MiniShop3\Tests\Integration\WebApi\Support\JourneyProductCatalog;
use PHPUnit\Framework\Attributes\Group;

/**
 * #821: guest Cart -> Order journey without customer login.
 *
 * The existing HeadlessStorefrontJourneyTest logs in before submitting, so it
 * does not protect the anonymous checkout path. Level: Integration/WebApi.
 */
#[Group('regression')]
final class GuestCheckoutRegressionTest extends WebApiTestCase
{
    public function testGuestCanBuildCartAndSubmitOrderWithoutLogin(): void
    {
        $this->modx->journeyTokens->putToken('guest-checkout', 0);

        $add = $this->dispatch('POST', '/api/v1/cart/add', [], [
            'id' => JourneyProductCatalog::FIXTURE_PRODUCT_ID,
            'count' => 2,
            'options' => ['color' => 'red'],
        ], [], 'guest-checkout');
        self::assertSame(HttpStatus::OK, $add['status'], $add['message']);
        $key = (string) ($add['data']['last_key'] ?? '');
        self::assertNotSame('', $key);

        $change = $this->dispatch('POST', '/api/v1/cart/change', [], [
            'product_key' => $key,
            'count' => 3,
        ], [], 'guest-checkout');
        self::assertSame(HttpStatus::OK, $change['status'], $change['message']);
        self::assertSame(3, $change['data']['status']['total_count'] ?? null);
        self::assertSame(300.0, $change['data']['status']['total_cost'] ?? null);

        $option = $this->dispatch('POST', '/api/v1/cart/change-option', [], [
            'product_key' => $key,
            'options' => ['color' => 'blue'],
        ], [], 'guest-checkout');
        self::assertSame(HttpStatus::OK, $option['status'], $option['message']);
        $key = (string) ($option['data']['last_key'] ?? $key);
        self::assertSame('blue', $option['data']['cart'][$key]['options']['color'] ?? null);

        $delivery = $this->dispatch('POST', '/api/v1/order/set', [], [
            'fields' => ['delivery_id' => JourneyOrder::FIXTURE_DELIVERY_ID],
        ], [], 'guest-checkout');
        self::assertSame(HttpStatus::OK, $delivery['status'], $delivery['message']);

        $payment = $this->dispatch('POST', '/api/v1/order/set', [], [
            'fields' => ['payment_id' => JourneyOrder::FIXTURE_PAYMENT_ID],
        ], [], 'guest-checkout');
        self::assertSame(HttpStatus::OK, $payment['status'], $payment['message']);

        $cost = $this->dispatch('GET', '/api/v1/order/cost', [], [], [], 'guest-checkout');
        self::assertSame(HttpStatus::OK, $cost['status']);
        self::assertSame(350.0, $cost['data']['cost'] ?? null);

        $submit = $this->dispatch('POST', '/api/v1/order/submit', [], ['data' => []], [], 'guest-checkout');
        self::assertSame(HttpStatus::OK, $submit['status'], $submit['message']);
        self::assertTrue($submit['success']);
        self::assertGreaterThan(0, (int) ($submit['data']['msorder'] ?? 0));
        self::assertSame('/checkout/success?order=501', $submit['data']['redirect'] ?? null);
    }
}
