<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Unit\Middleware;

use MiniShop3\Middleware\RequestIdentity;
use MiniShop3\Middleware\TokenFinalizeMiddleware;
use MiniShop3\Middleware\TokenMiddleware;
use MiniShop3\Router\ApiErrorCode;
use MiniShop3\Router\HttpStatus;
use MiniShop3\Router\Response;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

/**
 * TokenMiddleware resolves; TokenFinalizeMiddleware applies the 401/mint after
 * the rate limit. A client header alone must never mark an identity (#1136).
 */
final class TokenMiddlewareFlowTest extends TestCase
{
    private bool $startedSession = false;

    protected function setUp(): void
    {
        if (!class_exists(modX::class, false)) {
            require_once dirname(__DIR__, 2) . '/stubs/ModxStub.php';
        }

        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
            $this->startedSession = true;
        }

        $_SESSION = [];
        $_REQUEST = [];
        unset($_COOKIE['ms3_token'], $_SERVER['HTTP_MS3TOKEN']);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/v1/cart/get';
        $_REQUEST['route'] = '/api/v1/cart/get';
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_REQUEST = [];
        unset($_COOKIE['ms3_token'], $_SERVER['HTTP_MS3TOKEN']);

        if ($this->startedSession) {
            @session_destroy();
            $this->startedSession = false;
        }
    }

    public function testValidatedCustomerTokenIsMarked(): void
    {
        $token = new class {
            public function get(string $key): mixed
            {
                return $key === 'customer_id' ? 42 : null;
            }
        };

        $identity = new RequestIdentity();
        $middleware = new TokenMiddleware(
            $this->modxWithTokenService(resolve: ['token' => $token, 'reason' => 'ok']),
            $identity
        );

        $_SERVER['HTTP_MS3TOKEN'] = 'valid-token';

        self::assertNull($middleware->handle([]));
        self::assertSame(42, $identity->getCustomerId());
        self::assertNull($identity->getErrorCode());
        self::assertFalse($identity->isMintRequired());
    }

    public function testRejectedTokenIsDeferredNotReturned(): void
    {
        $identity = new RequestIdentity();
        $middleware = new TokenMiddleware(
            $this->modxWithTokenService(resolve: ['token' => null, 'reason' => 'missing']),
            $identity
        );

        $_SERVER['HTTP_MS3TOKEN'] = 'forged-token';

        // The limiter must still run: no 401 from TokenMiddleware itself.
        self::assertNull($middleware->handle([]));
        self::assertSame(0, $identity->getCustomerId());
        self::assertSame(ApiErrorCode::TOKEN_INVALID, $identity->getErrorCode());
        self::assertSame('ms3_err_token_invalid', $identity->getErrorMessage());
    }

    public function testMintIsDeferred(): void
    {
        $identity = new RequestIdentity();
        $middleware = new TokenMiddleware(
            $this->modxWithTokenService(
                resolve: ['token' => null, 'reason' => 'missing'],
                minted: 'fresh-anonymous-token'
            ),
            $identity
        );

        self::assertNull($middleware->handle([]));
        self::assertTrue($identity->isMintRequired());
        self::assertArrayNotHasKey('ms3_token', $_REQUEST);
    }

    public function testPublicRouteDoesNotRequireMint(): void
    {
        $_REQUEST['route'] = '/api/v1/product/list';
        $_SERVER['REQUEST_URI'] = '/api/v1/product/list';

        $identity = new RequestIdentity();
        $middleware = new TokenMiddleware(
            $this->modxWithTokenService(resolve: ['token' => null, 'reason' => 'missing']),
            $identity
        );

        self::assertNull($middleware->handle([]));
        self::assertFalse($identity->isMintRequired());
    }

    public function testFinalizeReturnsDeferred401(): void
    {
        $identity = new RequestIdentity();
        $identity->markRejected('token_invalid', 'ms3_err_token_invalid');

        $middleware = new TokenFinalizeMiddleware($this->modxWithTokenService(), $identity);
        $response = $middleware->handle([]);

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(HttpStatus::UNAUTHORIZED, $response->getStatusCode());
    }

    public function testFinalizeMintsAfterLimit(): void
    {
        $identity = new RequestIdentity();
        $identity->markMintRequired();

        $middleware = new TokenFinalizeMiddleware(
            $this->modxWithTokenService(minted: 'fresh-anonymous-token'),
            $identity
        );

        self::assertNull($middleware->handle([]));
        self::assertSame('fresh-anonymous-token', $_REQUEST['ms3_token']);
    }

    public function testFinalizeMintFailureReturns500(): void
    {
        $identity = new RequestIdentity();
        $identity->markMintRequired();

        $middleware = new TokenFinalizeMiddleware($this->modxWithTokenService(), $identity);
        $response = $middleware->handle([]);

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(HttpStatus::INTERNAL_SERVER_ERROR, $response->getStatusCode());
    }

    public function testFinalizeWithoutStateDoesNothing(): void
    {
        $middleware = new TokenFinalizeMiddleware($this->modxWithTokenService(), new RequestIdentity());

        self::assertNull($middleware->handle([]));
        self::assertArrayNotHasKey('ms3_token', $_REQUEST);
    }

    /**
     * @param array{token: object|null, reason: string} $resolve
     */
    private function modxWithTokenService(array $resolve = ['token' => null, 'reason' => 'missing'], string $minted = ''): modX
    {
        $tokenService = new class ($resolve, $minted) {
            /**
             * @param array{token: object|null, reason: string} $resolve
             */
            public function __construct(private array $resolve, private string $minted)
            {
            }

            public function resolveApiToken(string $token): array
            {
                return $this->resolve;
            }

            public function syncSessionFromToken(object $token): void
            {
            }

            public function generateCustomerToken(): array
            {
                return ['token' => $this->minted, 'expires' => 0, 'lifetime' => 0];
            }
        };

        $modx = new modX();
        $modx->services = new class ($tokenService) {
            public function __construct(private object $tokenService)
            {
            }

            public function has(string $key): bool
            {
                return $key === 'ms3_token_service';
            }

            public function get(string $key): mixed
            {
                return $key === 'ms3_token_service' ? $this->tokenService : null;
            }
        };

        return $modx;
    }
}
