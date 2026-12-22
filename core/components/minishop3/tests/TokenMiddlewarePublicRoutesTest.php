<?php

/**
 * Regression #408: cart/get must not be public (guest GET auto-mints);
 * publicRoutes prefixes stay in sync; ApiClient token keys stay machine-stable.
 *
 * Run: php tests/TokenMiddlewarePublicRoutesTest.php
 */

declare(strict_types=1);

require __DIR__ . '/stubs/ModxStub.php';
require __DIR__ . '/../vendor/autoload.php';

use MiniShop3\Middleware\TokenMiddleware;
use MODX\Revolution\modX;

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

$middlewareSrc = file_get_contents(__DIR__ . '/../src/Middleware/TokenMiddleware.php');
$cartSrc = file_get_contents(__DIR__ . '/../src/Controllers/Api/Web/CartController.php');

if ($middlewareSrc === false || $cartSrc === false) {
    $fail('unable to read source files');
}

if (!preg_match('/private array \$publicRoutes\s*=\s*\[(.*?)\];/s', $middlewareSrc, $match)) {
    $fail('publicRoutes array not found');
}

if (!preg_match_all("/'([^']+)'/", $match[1], $keys)) {
    $fail('no publicRoutes entries');
}

$publicRoutes = $keys[1];

if (in_array('/api/v1/cart/get', $publicRoutes, true)) {
    $fail('cart/get must not be public — otherwise guest GET never auto-mints a token (#408)');
}

if (in_array('/api/v1/product/', $publicRoutes, true)) {
    $fail('wide /api/v1/product/ prefix would publish the whole product group (#584)');
}

if (!str_contains($middlewareSrc, "'/api/v1/product/*/images'")) {
    $fail('publicRoutePatterns must include /api/v1/product/*/images');
}

foreach (
    [
        '/api/v1/product/get',
        '/api/v1/product/list',
        '/api/v1/product/filters',
        '/api/v1/category/get',
        '/api/v1/category/list',
        '/api/v1/category/tree',
        '/api/v1/delivery/get',
        '/api/v1/delivery/list',
        '/api/v1/delivery/webhook',
        '/api/v1/payment/get',
        '/api/v1/payment/list',
        '/api/v1/payment/webhook',
        '/api/v1/customer/token/get',
        '/api/v1/health',
    ] as $prefix
) {
    if (!in_array($prefix, $publicRoutes, true)) {
        $fail("publicRoutes missing expected prefix: {$prefix}");
    }
}

if (
    str_contains($cartSrc, "'Token is required'")
    || str_contains($cartSrc, '"Token is required"')
) {
    $fail('CartController must not hardcode Token is required — use lexicon');
}

if (!str_contains($cartSrc, "lexicon('ms3_customer_err_token_required')")) {
    $fail('CartController must resolve ms3_customer_err_token_required');
}

// ApiClient.isTokenError() matches raw keys in message — do not lexicon()-resolve them
if (str_contains($middlewareSrc, "lexicon('ms3_err_token_invalid')")) {
    $fail('TokenMiddleware must return raw key ms3_err_token_invalid (ApiClient contract)');
}

if (
    !str_contains($middlewareSrc, "'ms3_err_token_invalid'")
    && !str_contains($middlewareSrc, '"ms3_err_token_invalid"')
) {
    $fail('TokenMiddleware must pass raw ms3_err_token_invalid as message');
}

if (
    !str_contains($middlewareSrc, "ApiErrorCode::TOKEN_INVALID")
    && !str_contains($middlewareSrc, "Response::error('ms3_err_token_invalid'")
) {
    $fail('TokenMiddleware must expose token_invalid via errorWithCode or Response::error');
}

if (
    !str_contains($middlewareSrc, "'ms3_customer_err_token_create'")
    && !str_contains($middlewareSrc, '"ms3_customer_err_token_create"')
) {
    $fail('TokenMiddleware mint failure must use ms3_customer_err_token_create');
}

if (!str_contains($middlewareSrc, 'ApiErrorCode::INTERNAL_ERROR')) {
    $fail('TokenMiddleware mint failure must use internal_error (not token_required)');
}

if (
    !str_contains($middlewareSrc, '$route === $publicRoute')
    || !str_contains($middlewareSrc, "str_starts_with(\$route, \$publicRoute . '/')")
) {
    $fail('isPublicRoute must match exact path or segment prefix, not blind str_starts_with');
}

// A trailing slash makes `$publicRoute . '/'` produce `//`, which never
// matches /{id} routes (#903). Applies to every prefix, not just get/{id}.
foreach ($publicRoutes as $prefix) {
    if (str_ends_with($prefix, '/')) {
        $fail("publicRoutes prefix must not end with a slash: {$prefix}");
    }
}

// Runtime: trailing-slash entries would leave delivery/get/{id} closed (#579 review)
$middleware = new TokenMiddleware(new modX());
$isPublic = new ReflectionMethod(TokenMiddleware::class, 'isPublicRoute');

$_REQUEST['route'] = '/api/v1/delivery/get/5';
if ($isPublic->invoke($middleware, '/') !== true) {
    $fail('delivery/get/{id} must stay public after exact/segment match');
}

$_REQUEST['route'] = '/api/v1/payment/get/3';
if ($isPublic->invoke($middleware, '/') !== true) {
    $fail('payment/get/{id} must stay public after exact/segment match');
}

$_REQUEST['route'] = '/api/v1/delivery/webhook/7';
if ($isPublic->invoke($middleware, '/') !== true) {
    $fail('delivery/webhook/{id} must be public (#903)');
}

$_REQUEST['route'] = '/api/v1/payment/webhook/1';
if ($isPublic->invoke($middleware, '/') !== true) {
    $fail('payment/webhook/{id} must be public (#903)');
}

unset($_REQUEST['route']);

if (
    !str_contains($middlewareSrc, "'ms3_err_token_expired'")
    && !str_contains($middlewareSrc, '"ms3_err_token_expired"')
) {
    $fail('TokenMiddleware expired path must keep raw ms3_err_token_expired');
}

fwrite(STDOUT, "OK TokenMiddlewarePublicRoutesTest\n");
exit(0);
