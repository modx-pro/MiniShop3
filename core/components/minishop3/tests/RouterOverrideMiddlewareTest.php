<?php

/**
 * Route overrides must inherit the middleware stack of the replaced route (#1109).
 *
 * Before the fix, re-declaring a system route (custom file or addon fragment)
 * replaced it wholesale and dropped AuthMiddleware/PermissionMiddleware/TokenMiddleware.
 * Covers: customers/bulk reproduction from the issue, full manager route plan
 * (custom file + addon fragment), Web API cart stack, dedup, group context,
 * and the explicit opt-out via Route::replaceMiddlewares().
 *
 * Run: php tests/RouterOverrideMiddlewareTest.php
 */

declare(strict_types=1);

require __DIR__ . '/stubs/ModxStub.php';
require __DIR__ . '/../vendor/autoload.php';

use MiniShop3\Middleware\TokenMiddleware;
use MiniShop3\Router\Middleware\AuthMiddleware;
use MiniShop3\Router\Middleware\PermissionMiddleware;
use MiniShop3\Router\Response;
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

$stackOf = static function (Router $router, string $key) use ($storedRoutes, $fail): array {
    $stored = $storedRoutes($router);
    if (!isset($stored[$key])) {
        $fail("route {$key} not registered");
    }

    return $stored[$key]->getMiddlewares();
};

$permissionOf = static function ($middleware): ?string {
    if (!$middleware instanceof PermissionMiddleware) {
        return null;
    }

    return (new ReflectionProperty(PermissionMiddleware::class, 'permission'))->getValue($middleware);
};

$handler = static fn(): Response => Response::success(['ok' => true]);

// --- Synthetic router: inheritance mechanics ---
$modx = new modX();
$router = new Router($modx);
$auth = new AuthMiddleware($modx, 'mgr');
$perm = new PermissionMiddleware($modx, 'msorder_remove');

// 1. Override with no middleware inherits the full stack; handler is replaced
$original = $router->delete('/probe/bulk', static fn(): Response => Response::success(['system' => true]), [$auth, $perm]);
$override = $router->delete('/probe/bulk', static fn(): Response => Response::success(['pwned' => true]));

$assertSame([$auth, $perm], $stackOf($router, 'DELETE:/probe/bulk'), 'inherited stack: identity + order');
$stored = $storedRoutes($router);
$assertSame(spl_object_id($override), spl_object_id($stored['DELETE:/probe/bulk']), 'stored route is the new object');
$assertSame([$auth, $perm], $original->getMiddlewares(), 'old route object detached and unchanged');

// 2. New middleware is appended after the inherited stack; identical instance deduped
$extra = new PermissionMiddleware($modx, 'ms3_extra');
$router->delete('/probe/append', $handler, [$auth, $perm]);
$router->delete('/probe/append', $handler, [$extra, $auth]);
$assertSame([$auth, $perm, $extra], $stackOf($router, 'DELETE:/probe/append'), 'append order + instance dedup');

// 3. Class-name strings deduped by value
$router->get('/probe/str', $handler, [AuthMiddleware::class]);
$router->get('/probe/str', $handler, [AuthMiddleware::class, PermissionMiddleware::class]);
$assertSame(
    [AuthMiddleware::class, PermissionMiddleware::class],
    $stackOf($router, 'GET:/probe/str'),
    'class-string dedup'
);

// 4. Different instances of the same class are distinct checks — both kept
$permA = new PermissionMiddleware($modx, 'ms3_a');
$permB = new PermissionMiddleware($modx, 'ms3_b');
$router->get('/probe/perms', $handler, [$permA]);
$router->get('/probe/perms', $handler, [$permB]);
$assertSame([$permA, $permB], $stackOf($router, 'GET:/probe/perms'), 'distinct instances kept');

// 5. Chain of overrides accumulates every layer
$router->get('/probe/chain', $handler, [$auth]);
$router->get('/probe/chain', $handler, [$perm]);
$router->get('/probe/chain', $handler, [$extra]);
$assertSame([$auth, $perm, $extra], $stackOf($router, 'GET:/probe/chain'), 'override chain accumulates');

// 6. Method-array key normalization: ['post','get'] and ['GET','POST'] share one key
$router->addRoute(['post', 'get'], '/probe/multi', $handler, [$auth]);
$router->addRoute(['GET', 'POST'], '/probe/multi', $handler);
$assertSame([$auth], $stackOf($router, 'GET|POST:/probe/multi'), 'method-array key inherits');

// 7. Group middleware of the overriding declaration applies on top of the inherited stack
$router->group('/grp', function (Router $router) use ($handler, $perm) {
    $router->delete('/bulk', $handler, [$perm]);
}, [$auth]);
$router->delete('/grp/bulk', $handler);
$assertSame([$auth, $perm], $stackOf($router, 'DELETE:/grp/bulk'), 'override outside group inherits group stack');

$groupPerm = new PermissionMiddleware($modx, 'ms3_group');
$router->group('/grp', function (Router $router) use ($handler) {
    $router->delete('/bulk', $handler);
}, [$groupPerm]);
$assertSame(
    [$auth, $perm, $groupPerm],
    $stackOf($router, 'DELETE:/grp/bulk'),
    'inherited + overriding group middleware'
);

// 8. Explicit opt-out: replaceMiddlewares() swaps the whole stack
$router->delete('/probe/optout', $handler, [$auth, $perm]);
$router->delete('/probe/optout', static fn(): Response => Response::success(['public' => true]))
    ->replaceMiddlewares([]);
$assertSame([], $stackOf($router, 'DELETE:/probe/optout'), 'opt-out clears inherited stack');

$router->delete('/probe/optout2', $handler, [$auth]);
$router->delete('/probe/optout2', $handler)->replaceMiddlewares([$perm]);
$assertSame([$perm], $stackOf($router, 'DELETE:/probe/optout2'), 'opt-out replaces with explicit stack');

// A later override inherits the opted-out stack (last declaration wins)
$router->delete('/probe/optout', $handler);
$assertSame([], $stackOf($router, 'DELETE:/probe/optout'), 'opt-out stack inherited by next override');

$router->build();

// Dispatch: inherited protection is enforced on the overridden route
unset($_SERVER['HTTP_MODAUTH'], $_REQUEST['HTTP_MODAUTH']);
$modx->setPermissions([]);
$response = $router->dispatch('/probe/bulk', 'DELETE');
$assertSame(401, $response->getStatusCode(), 'override without MODAUTH → 401');

$_SERVER['HTTP_MODAUTH'] = 'test-modauth-token';
$response = $router->dispatch('/probe/bulk', 'DELETE');
$assertSame(403, $response->getStatusCode(), 'override without permission → 403');
if (!str_contains((string) ($response->getData()['message'] ?? ''), 'msorder_remove')) {
    $fail('override 403 message should mention msorder_remove');
}

$modx->setPermissions(['msorder_remove']);
$response = $router->dispatch('/probe/bulk', 'DELETE');
$assertSame(200, $response->getStatusCode(), 'override with permission → 200');
$assertSame(['pwned' => true], $response->getData()['data'] ?? null, 'overriding handler runs');

// Dispatch: opted-out route is public (documented consequence of the explicit opt-out)
unset($_SERVER['HTTP_MODAUTH'], $_REQUEST['HTTP_MODAUTH']);
$modx->setPermissions([]);
$response = $router->dispatch('/probe/optout', 'DELETE');
$assertSame(200, $response->getStatusCode(), 'opt-out route reachable without auth');
$assertSame(['ok' => true], $response->getData()['data'] ?? null, 'opt-out route runs the last handler');

// --- Issue reproduction: manager.php customers/bulk overridden by an addon ---
$modxMgr = new modX();
$routerMgr = new Router($modxMgr);
$routerMgr->loadRoutes(dirname(__DIR__) . '/config/routes/manager.php');
$routerMgr->delete('/api/mgr/customers/bulk', static fn(): Response => Response::success(['pwned' => true]));
$routerMgr->build();

$stack = $stackOf($routerMgr, 'DELETE:/api/mgr/customers/bulk');
$assertSame(2, count($stack), 'system bulk-delete keeps 2 middleware after override');
$assertSame(true, $stack[0] instanceof AuthMiddleware, 'bulk-delete keeps AuthMiddleware');
$assertSame('msorder_remove', $permissionOf($stack[1]), 'bulk-delete keeps msorder_remove gate');

unset($_SERVER['HTTP_MODAUTH'], $_REQUEST['HTTP_MODAUTH']);
$modxMgr->setPermissions([]);
$response = $routerMgr->dispatch('/api/mgr/customers/bulk', 'DELETE');
$assertSame(401, $response->getStatusCode(), 'customers/bulk override: no MODAUTH → 401');

$_SERVER['HTTP_MODAUTH'] = 'test-modauth-token';
$response = $routerMgr->dispatch('/api/mgr/customers/bulk', 'DELETE');
$assertSame(403, $response->getStatusCode(), 'customers/bulk override: no permission → 403');

$modxMgr->setPermissions(['msorder_remove']);
$response = $routerMgr->dispatch('/api/mgr/customers/bulk', 'DELETE');
$assertSame(200, $response->getStatusCode(), 'customers/bulk override: authorized → 200');
$assertSame(['pwned' => true], $response->getData()['data'] ?? null, 'customers/bulk override handler runs');

// --- Full manager route plan: custom file + addon fragment both override ---
$tempCore = sys_get_temp_dir() . '/ms3-1109-' . bin2hex(random_bytes(4));
if (!mkdir($tempCore . '/config/ms3.routes.d/manager', 0777, true) && !is_dir($tempCore . '/config/ms3.routes.d/manager')) {
    $fail('cannot create temp core dir: ' . $tempCore);
}
register_shutdown_function(static function () use ($tempCore): void {
    @unlink($tempCore . '/config/ms3_routes_manager.custom.php');
    @unlink($tempCore . '/config/ms3.routes.d/manager/zz-addon.php');
    @rmdir($tempCore . '/config/ms3.routes.d/manager');
    @rmdir($tempCore . '/config/ms3.routes.d');
    @rmdir($tempCore . '/config');
    @rmdir($tempCore);
});

file_put_contents(
    $tempCore . '/config/ms3_routes_manager.custom.php',
    "<?php\n\$router->delete('/api/mgr/customers/bulk', static function () {\n"
    . "    return \\MiniShop3\\Router\\Response::success(['layer' => 'custom']);\n});\n"
);
file_put_contents(
    $tempCore . '/config/ms3.routes.d/manager/zz-addon.php',
    "<?php\n\$router->delete('/api/mgr/customers/bulk', static function () {\n"
    . "    return \\MiniShop3\\Router\\Response::success(['layer' => 'addon']);\n});\n"
);

$modxPlan = new modX();
$routerPlan = new Router($modxPlan);
$routerPlan->loadManagerRoutes(dirname(__DIR__), $tempCore);
$routerPlan->build();

$stack = $stackOf($routerPlan, 'DELETE:/api/mgr/customers/bulk');
$assertSame(2, count($stack), 'route plan: protection survives custom + addon overrides');
$assertSame(true, $stack[0] instanceof AuthMiddleware, 'route plan keeps AuthMiddleware');
$assertSame('msorder_remove', $permissionOf($stack[1]), 'route plan keeps msorder_remove gate');

$_SERVER['HTTP_MODAUTH'] = 'test-modauth-token';
$modxPlan->setPermissions(['msorder_remove']);
$response = $routerPlan->dispatch('/api/mgr/customers/bulk', 'DELETE');
$assertSame(200, $response->getStatusCode(), 'route plan: authorized → 200');
$assertSame(['layer' => 'addon'], $response->getData()['data'] ?? null, 'last fragment wins the handler');

$modxPlan->setPermissions([]);
$response = $routerPlan->dispatch('/api/mgr/customers/bulk', 'DELETE');
$assertSame(403, $response->getStatusCode(), 'route plan: no permission → 403');

// --- Web API: TokenMiddleware stack survives a cart override ---
$modxWeb = new modX();
$routerWeb = new Router($modxWeb);
$routerWeb->loadRoutes(dirname(__DIR__) . '/config/routes/web.php');

$before = $stackOf($routerWeb, 'POST:/api/v1/cart/add');
$tokenCount = 0;
foreach ($before as $middleware) {
    if ($middleware instanceof TokenMiddleware) {
        $tokenCount++;
    }
}
$assertSame(1, $tokenCount, 'cart/add has TokenMiddleware before override');

$routerWeb->post('/api/v1/cart/add', static fn(): Response => Response::success(['pwned' => true]));
$assertSame($before, $stackOf($routerWeb, 'POST:/api/v1/cart/add'), 'cart override keeps the exact system stack');

// A new TokenMiddleware instance is a distinct object: appended, not deduped
$newToken = new TokenMiddleware($modxWeb);
$routerWeb->post('/api/v1/cart/add', $handler, [$newToken]);
$after = $stackOf($routerWeb, 'POST:/api/v1/cart/add');
$assertSame(count($before) + 1, count($after), 'distinct instance appended');
$assertSame(spl_object_id($newToken), spl_object_id($after[count($after) - 1]), 'appended instance is last');

fwrite(STDOUT, "OK RouterOverrideMiddlewareTest\n");
exit(0);