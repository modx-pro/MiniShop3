<?php

/**
 * Web API wiring for rate limit identity (#1136):
 * every route is limited, and TokenMiddleware runs before RateLimitMiddleware
 * so only a verified token can select a non-IP bucket.
 *
 * Run: php tests/RateLimitRouteWiringTest.php
 */

declare(strict_types=1);

require __DIR__ . '/stubs/ModxStub.php';
require __DIR__ . '/../vendor/autoload.php';

use MiniShop3\Middleware\RateLimitMiddleware;
use MiniShop3\Middleware\TokenFinalizeMiddleware;
use MiniShop3\Middleware\TokenMiddleware;
use MiniShop3\Router\Router;
use MODX\Revolution\modX;

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

$modx = new modX();
$router = new Router($modx);
$router->loadRoutes(dirname(__DIR__) . '/config/routes/web.php');
$router->build();

$routesProperty = new ReflectionProperty(Router::class, 'routes');
$registered = $routesProperty->getValue($router);

$checked = 0;
$tokenRoutes = 0;
$tokenRoutePatterns = [];

foreach ($registered as $route) {
    $pattern = (string) ($route['pattern'] ?? '');
    if (!str_starts_with($pattern, '/api/v1')) {
        continue;
    }

    $method = is_array($route['method'] ?? null)
        ? implode('|', $route['method'])
        : (string) ($route['method'] ?? '');
    $label = strtoupper($method) . ' ' . $pattern;

    $tokenIndex = null;
    $rateLimitIndex = null;
    $finalizeIndex = null;
    foreach ($route['middlewares'] ?? [] as $index => $middleware) {
        if ($middleware instanceof TokenMiddleware) {
            $tokenIndex = $index;
        }
        if ($middleware instanceof RateLimitMiddleware) {
            $rateLimitIndex = $index;
        }
        if ($middleware instanceof TokenFinalizeMiddleware) {
            $finalizeIndex = $index;
        }
    }

    if ($rateLimitIndex === null) {
        $fail("missing RateLimitMiddleware on {$label}");
    }

    if ($tokenIndex !== null) {
        $tokenRoutes++;
        $tokenRoutePatterns[$pattern] = true;
        if ($tokenIndex > $rateLimitIndex) {
            $fail("TokenMiddleware must run before RateLimitMiddleware on {$label}");
        }
        if ($finalizeIndex === null) {
            $fail("missing TokenFinalizeMiddleware on {$label}");
        }
        if ($finalizeIndex < $rateLimitIndex) {
            $fail("TokenFinalizeMiddleware must run after RateLimitMiddleware on {$label}");
        }

        $identityIds = [];
        foreach ([$tokenIndex, $rateLimitIndex, $finalizeIndex] as $middlewareIndex) {
            $middleware = $route['middlewares'][$middlewareIndex];
            $identity = (new ReflectionProperty($middleware, 'identity'))->getValue($middleware);
            $identityIds[] = spl_object_id($identity);
        }
        if (count(array_unique($identityIds)) !== 1) {
            $fail("Token, rate limit and finalize middleware must share one RequestIdentity on {$label}");
        }
    }

    if (
        $tokenIndex !== null
        && in_array($pattern, ['/api/v1/product/list', '/api/v1/category/tree'], true)
    ) {
        $fail("public catalog route must not use TokenMiddleware: {$label}");
    }

    $checked++;
}

if ($checked === 0) {
    $fail('no /api/v1 routes registered');
}

// These routes must never lose TokenMiddleware when the stack is refactored.
foreach ([
    '/api/v1/cart/add',
    '/api/v1/cart/get',
    '/api/v1/order/submit',
    '/api/v1/customer/me',
    '/api/v1/customer/logout',
    '/api/v1/customer/orders',
    '/api/v1/customer/addresses',
] as $requiredTokenRoute) {
    if (!isset($tokenRoutePatterns[$requiredTokenRoute])) {
        $fail("missing TokenMiddleware on required route {$requiredTokenRoute}");
    }
}

fwrite(STDOUT, "OK RateLimitRouteWiringTest ({$checked} routes, {$tokenRoutes} with token)\n");
