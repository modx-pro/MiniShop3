<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Integration\WebApi;

use MiniShop3\Router\HttpStatus;
use PHPUnit\Framework\Attributes\Group;

/**
 * #821: token/session security regressions for public Web API.
 *
 * Runs in the mandatory full `composer test` gate (WebApi suite).
 * A revoked, expired or forged token must never
 * reach a protected endpoint, and the error envelope stays machine-readable.
 */
#[Group('regression')]
final class WebApiTokenSecurityRegressionTest extends WebApiTestCase
{
    public function testRevokedTokenIsRejectedAfterItWasValid(): void
    {
        $this->modx->journeyTokens->putToken('revoked-token', 42);
        $valid = $this->dispatch('GET', '/api/v1/cart/get', [], [], [], 'revoked-token');
        self::assertSame(HttpStatus::OK, $valid['status']);

        $this->modx->journeyTokens->forget('revoked-token');
        $revoked = $this->dispatch('GET', '/api/v1/cart/get', [], [], [], 'revoked-token');

        $this->assertApiError($revoked, HttpStatus::UNAUTHORIZED, 'ms3_err_token_invalid');
        self::assertArrayHasKey('error_code', $revoked['body']);
        self::assertIsString($revoked['body']['error_code']);
    }

    public function testExpiredTokenIsRejectedWithDedicatedReason(): void
    {
        $this->modx->journeyTokens->putToken(
            'old-token',
            42,
            date('Y-m-d H:i:s', time() - 60)
        );

        $res = $this->dispatch('GET', '/api/v1/cart/get', [], [], [], 'old-token');

        $this->assertApiError($res, HttpStatus::UNAUTHORIZED, 'ms3_err_token_expired');
    }

    public function testUnknownTokenCannotImpersonateCustomer(): void
    {
        $res = $this->dispatch('GET', '/api/v1/cart/get', [], [], [], 'never-issued');

        $this->assertApiError($res, HttpStatus::UNAUTHORIZED, 'ms3_err_token_invalid');
        self::assertNull($res['data']);
    }
}
