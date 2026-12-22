<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Unit\Utils;

use MiniShop3\Utils\CsrfGuard;
use PHPUnit\Framework\TestCase;

/**
 * CSRF: cookie-аутентифицированные мутации (GHSA-hmww-hmfq-gf3r).
 */
final class CsrfGuardTest extends TestCase
{
    public function testSafeMethodsAreAlwaysAllowed(): void
    {
        foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
            self::assertTrue(CsrfGuard::allowsCookieMutation($method, '', '', false), $method);
        }
    }

    public function testMutationWithRequestedWithHeaderIsAllowed(): void
    {
        self::assertTrue(CsrfGuard::allowsCookieMutation('POST', '', '', true));
        self::assertTrue(CsrfGuard::allowsCookieMutation('PUT', 'https://evil.test', 'shop.test', true));
    }

    public function testMutationFromSameOriginIsAllowed(): void
    {
        self::assertTrue(CsrfGuard::allowsCookieMutation('POST', 'https://shop.test', 'shop.test', false));
    }

    public function testMutationFromSameOriginWithPortIsAllowed(): void
    {
        self::assertTrue(CsrfGuard::allowsCookieMutation('POST', 'https://shop.test:8443', 'shop.test', false));
    }

    public function testCrossOriginMutationIsRejected(): void
    {
        self::assertFalse(CsrfGuard::allowsCookieMutation('POST', 'https://evil.test', 'shop.test', false));
        self::assertFalse(CsrfGuard::allowsCookieMutation('PUT', 'https://evil.test', 'shop.test', false));
        self::assertFalse(CsrfGuard::allowsCookieMutation('DELETE', 'https://evil.test', 'shop.test', false));
    }

    public function testMutationWithoutOriginOrHeaderIsRejected(): void
    {
        self::assertFalse(CsrfGuard::allowsCookieMutation('POST', '', 'shop.test', false));
    }

    public function testInvalidOriginIsRejected(): void
    {
        self::assertFalse(CsrfGuard::allowsCookieMutation('POST', 'not a url', 'shop.test', false));
    }

    public function testMutationMethodDetection(): void
    {
        self::assertTrue(CsrfGuard::isMutationMethod('post'));
        self::assertTrue(CsrfGuard::isMutationMethod('PATCH'));
        self::assertFalse(CsrfGuard::isMutationMethod('GET'));
        self::assertFalse(CsrfGuard::isMutationMethod('OPTIONS'));
    }
}
