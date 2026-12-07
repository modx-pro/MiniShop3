<?php

/**
 * Chained Route::middleware()/name() must reach the stored route and dispatch (#1110).
 *
 * Router stores Route objects live; before the fix addRoute() stored a toArray()
 * copy, so chained calls modified a detached object and protection silently vanished.
 *
 * Run: php tests/RouterChainedMiddlewareTest.php
 */

declare(strict_types=1);

require __DIR__ . '/stubs/ModxStub.php';
require __DIR__ . '/../vendor/autoload.php';

use MiniShop3\Router\Middleware\AuthMiddleware;
use MiniShop3\Router\Middleware\PermissionMiddleware;
use MiniShop3\Router\Response;
use MiniShop3\Router\Route;
use MiniShop3\Router\Router;
use MODX\Revolution\modX;

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

$assertSame = static function ($expected, $actual, string $label) use ($fail): void {
    if ($actual !== $expected) {
        $fail(sprintf(
            "%s:\nexpected: %s\nactual:   %s",
            $label,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
};

$storedRoutes = static function (Router $router): array {
    return (new ReflectionProperty(Router::class, 'routes'))->getValue($router);
};

$handler = static fn(): Response => Response::success(['ok' => true]);

$modx = new modX();
$router = new Router($modx);

// 1. Chained middleware is stored on the dispatched route object
$chained = $router->get('/probe/chained', $handler)
    ->middleware(new AuthMiddleware($modx, 'mgr'));

$stored = $storedRoutes($router);
if (!isset($stored['GET:/probe/chained'])) {
    $fail('GET:/probe/chained not registered');
}
$route = $stored['GET:/probe/chained'];
$assertSame(true, $route instanceof Route, 'stored entry is a Route object');
$assertSame(spl_object_id($chained), spl_object_id($route), 'stored route is the returned object');
$assertSame(1, count($route->getMiddlewares()), 'chained middleware stored');
$assertSame(true, $route->getMiddlewares()[0] instanceof AuthMiddleware, 'chained middleware type');

// 2. Chained name() propagates too (same detached-copy bug)
$router->get('/probe/named', $handler)->name('probe.named');
$stored = $storedRoutes($router);
$assertSame('probe.named', $stored['GET:/probe/named']->toArray()['name'], 'chained name stored');

// 3. Several chained calls accumulate in order
$perm = new PermissionMiddleware($modx, 'ms3_probe');
$router->get('/probe/multi', $handler)
    ->middleware(new AuthMiddleware($modx, 'mgr'))
    ->middleware([$perm]);
$stored = $storedRoutes($router);
$stack = $stored['GET:/probe/multi']->getMiddlewares();
$assertSame(2, count($stack), 'chained stack size');
$assertSame(spl_object_id($perm), spl_object_id($stack[1]), 'chained order preserved');

$router->build();

// 4. Dispatch enforces the chained AuthMiddleware
unset($_SERVER['HTTP_MODAUTH'], $_REQUEST['HTTP_MODAUTH']);
$response = $router->dispatch('/probe/chained', 'GET');
$assertSame(401, $response->getStatusCode(), 'chained auth: missing MODAUTH → 401');

$_SERVER['HTTP_MODAUTH'] = 'test-modauth-token';
$response = $router->dispatch('/probe/chained', 'GET');
$assertSame(200, $response->getStatusCode(), 'chained auth: valid MODAUTH → 200');
$assertSame(['ok' => true], $response->getData()['data'] ?? null, 'chained auth: handler payload');

// 5. Dispatch enforces a chained PermissionMiddleware as well
$modx->setPermissions([]);
$response = $router->dispatch('/probe/multi', 'GET');
$assertSame(403, $response->getStatusCode(), 'chained permission: missing perm → 403');
if (!str_contains((string) ($response->getData()['message'] ?? ''), 'ms3_probe')) {
    $fail('chained permission: message should mention ms3_probe');
}

$modx->setPermissions(['ms3_probe']);
$response = $router->dispatch('/probe/multi', 'GET');
$assertSame(200, $response->getStatusCode(), 'chained permission: granted → 200');

// 6. Real config: /api/mgr/user/info chains its own AuthMiddleware (manager.php:54).
// Group auth + chained auth must both be stored now.
$modxConfig = new modX();
$routerConfig = new Router($modxConfig);
$routerConfig->loadRoutes(dirname(__DIR__) . '/config/routes/manager.php');

$stored = $storedRoutes($routerConfig);
if (!isset($stored['GET:/api/mgr/user/info'])) {
    $fail('GET:/api/mgr/user/info not registered');
}
$authCount = 0;
foreach ($stored['GET:/api/mgr/user/info']->getMiddlewares() as $middleware) {
    if ($middleware instanceof AuthMiddleware) {
        $authCount++;
    }
}
$assertSame(2, $authCount, 'user/info stores group + chained AuthMiddleware');

fwrite(STDOUT, "OK RouterChainedMiddlewareTest\n");
exit(0);