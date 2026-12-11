<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Unit\Services\Order;

use MiniShop3\Services\Order\OrderSubmitHandler;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Regression tests for #891: the post-submit thanks redirect must be absolute.
 *
 * With the default makeUrl() scheme MODX returns a path without a leading
 * slash ("spasibo/?msorder=…"), which browsers resolve relative to the
 * checkout page — a form outside the site root ended on a 404 after the
 * order was already created.
 */
final class OrderSubmitThanksRedirectTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(modX::class, false)) {
            require_once dirname(__DIR__, 3) . '/stubs/ModxStub.php';
        }
    }

    public function testThanksRedirectUsesFullScheme(): void
    {
        $modx = $this->fakeModx();
        $handler = $this->handler($modx);

        $method = new ReflectionMethod(OrderSubmitHandler::class, 'buildThanksRedirect');
        $redirect = $method->invoke($handler, 7, 'web', 'uuid-42');

        self::assertSame('full', $modx->lastScheme);
        self::assertSame(7, $modx->lastId);
        self::assertSame('web', $modx->lastContext);
        self::assertSame(['msorder' => 'uuid-42'], $modx->lastArgs);
        self::assertStringStartsWith('https://example.test/spasibo/', $redirect);
        self::assertStringEndsWith('?msorder=uuid-42', $redirect);
    }

    public function testThanksRedirectNeverReturnsBareRelativePath(): void
    {
        $modx = $this->fakeModx();
        $handler = $this->handler($modx);

        $method = new ReflectionMethod(OrderSubmitHandler::class, 'buildThanksRedirect');
        $redirect = $method->invoke($handler, 7, 'web', 'uuid-42');

        // The pre-fix default-scheme shape was "spasibo/?msorder=…" — no leading slash, no host.
        self::assertNotSame('spasibo/?msorder=uuid-42', $redirect);
        self::assertTrue(
            str_starts_with($redirect, '/') || str_contains($redirect, '://'),
            'Redirect must be root-relative or absolute, got: ' . $redirect
        );
    }

    private function handler(modX $modx): OrderSubmitHandler
    {
        $handler = (new ReflectionClass(OrderSubmitHandler::class))->newInstanceWithoutConstructor();
        $prop = new ReflectionProperty(OrderSubmitHandler::class, 'modx');
        $prop->setValue($handler, $modx);

        return $handler;
    }

    /**
     * Fake modX whose makeUrl mimics MODX scheme handling for a root-level
     * thanks page: default scheme yields a bare relative path, 'full' yields
     * an absolute URL.
     */
    private function fakeModx(): modX
    {
        return new class extends modX {
            public mixed $lastId = null;

            public mixed $lastArgs = null;

            public mixed $lastContext = null;

            public mixed $lastScheme = null;

            public function makeUrl($id, $context = '', $args = '', $scheme = -1, array $options = [])
            {
                $this->lastId = $id;
                $this->lastArgs = $args;
                $this->lastContext = $context;
                $this->lastScheme = $scheme;

                $query = is_array($args) ? ('?' . http_build_query($args)) : (string) $args;

                return $scheme === 'full'
                    ? 'https://example.test/spasibo/' . $query
                    : 'spasibo/' . $query;
            }
        };
    }
}
