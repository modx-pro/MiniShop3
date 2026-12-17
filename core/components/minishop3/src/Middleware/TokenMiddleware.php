<?php

namespace MiniShop3\Middleware;

use MiniShop3\Router\Middleware\MiddlewareInterface;
use MiniShop3\Router\ApiErrorCode;
use MiniShop3\Services\TokenService;
use MiniShop3\Utils\CookieHelper;
use MiniShop3\Utils\SessionHelper;
use MODX\Revolution\modX;

/**
 * Middleware for authorization token verification (Web API)
 *
 * Token resolution order:
 * 1. Authorization: Bearer header (mobile apps)
 * 2. HTTP_MS3TOKEN header (legacy)
 * 3. httpOnly cookie `ms3_token` (injected into $_REQUEST for controllers)
 * 4. Session cache (still DB-validated)
 *
 * Query-string `ms3_token` is stripped and never accepted as API credentials (#576).
 * Cookie injection at start of handle() copies $_COOKIE['ms3_token'] → $_REQUEST['ms3_token']
 * for backward compatibility with controllers reading $_REQUEST.
 *
 * Public endpoints (token/get, logout): token is optional. Catalog and health
 * routes do not use this middleware at all.
 * Non-public endpoints (including cart/get) without a token are marked for minting;
 * TokenFinalizeMiddleware mints the anonymous API token after the rate limit passed.
 *
 * Runs before RateLimitMiddleware: it may open the PHP session and hydrate a
 * validated token, but it never rejects or mints. The 401 and the mint are
 * deferred to TokenFinalizeMiddleware so the limiter gates both.
 */
class TokenMiddleware implements MiddlewareInterface
{
    private modX $modx;

    private RequestIdentity $identity;

    /** @var list<string> Prefixes matched exactly or as path segment; missing token skips auto-mint */
    private array $publicRoutes = [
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
        '/api/v1/payment/webhook/',
        '/api/v1/customer/token/get',
        '/api/v1/customer/logout',
        '/api/v1/health',
    ];

    /**
     * Glob patterns (`*` = one path segment). Keeps /{id}/images public without
     * opening the whole `/api/v1/product/*` group via a prefix (#584).
     *
     * @var list<string>
     */
    private array $publicRoutePatterns = [
        '/api/v1/product/*/images',
    ];

    /**
     * @param modX $modx MODX instance
     * @param RequestIdentity|null $identity Shared request identity (RateLimitMiddleware buckets)
     */
    public function __construct(modX $modx, ?RequestIdentity $identity = null)
    {
        $this->modx = $modx;
        $this->identity = $identity ?? new RequestIdentity();
    }

    /**
     * @param array $params URL parameters from router
     * @return null Always continues; the 401/mint is applied by TokenFinalizeMiddleware
     */
    public function handle(array $params)
    {
        // CORS preflight must not mint tokens or touch session (#634).
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
            return null;
        }

        $this->stripQueryStringApiTokens();

        // Cookie injection: make cookie token available via $_REQUEST for backward compat
        $cookieToken = CookieHelper::getTokenFromCookie();
        if (!empty($cookieToken) && empty($_REQUEST['ms3_token'])) {
            $_REQUEST['ms3_token'] = $cookieToken;
        }

        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $isPublic = $this->isPublicRoute($uri);

        SessionHelper::ensureActive();

        /** @var TokenService $tokenService */
        $tokenService = $this->modx->services->get('ms3_token_service');

        // Hydrate request token from session cache (still validated below).
        if (
            !$isPublic
            && !empty($_SESSION['ms3']['customer_token'])
            && empty($_REQUEST['ms3_token'])
        ) {
            $_REQUEST['ms3_token'] = (string) $_SESSION['ms3']['customer_token'];
        }

        // Resolve token (middleware order; login bind uses getBindableTokenString)
        $token = TokenService::resolveTokenFromRequest();

        // If a token is present, always validate it (do not skip via session bypass).
        if ($token !== '') {
            $resolved = $tokenService->resolveApiToken($token);

            if ($resolved['reason'] === 'ok' && $resolved['token'] !== null) {
                // Only a token validated against the database may change the rate-limit identity.
                $this->identity->markVerified((int) $resolved['token']->get('customer_id'));
                $tokenService->syncSessionFromToken($resolved['token']);
                $_REQUEST['ms3_token'] = $token;

                return null;
            }

            $this->clearClientTokenState();

            if ($resolved['reason'] === 'expired') {
                if (!$isPublic) {
                    $this->modx->log(
                        modX::LOG_LEVEL_INFO,
                        '[TokenMiddleware] Rejected expired API token.'
                    );
                    // Deferred: TokenFinalizeMiddleware sends the 401 after the rate limit.
                    $this->identity->markRejected(ApiErrorCode::TOKEN_EXPIRED, 'ms3_err_token_expired');
                }
            } elseif (!$isPublic) {
                $this->modx->log(
                    modX::LOG_LEVEL_ERROR,
                    '[TokenMiddleware] Token not found in database.'
                );
                // Keep machine-stable keys in message — ApiClient.isTokenError() matches them
                $this->identity->markRejected(ApiErrorCode::TOKEN_INVALID, 'ms3_err_token_invalid');
            }

            return null;
        }

        if (!$isPublic && !empty($_SESSION['ms3']['customer_id'])) {
            // Stale session identity without a resolvable token must not bypass revoke.
            $this->clearClientTokenState();
        }

        if (!$isPublic) {
            // Mint is deferred until after the rate limit (TokenFinalizeMiddleware).
            $this->identity->markMintRequired();
        }

        return null;
    }

    /**
     * Clear cookie, request and session token identity after reject/expiry.
     */
    private function clearClientTokenState(): void
    {
        CookieHelper::clearTokenCookie($this->modx);
        unset(
            $_REQUEST['ms3_token'],
            $_SESSION['ms3']['customer_token'],
            $_SESSION['ms3']['customer_token_expires'],
            $_SESSION['ms3']['customer_id']
        );
    }

    /**
     * Remove API session token from the query string so controllers cannot pick it up (#576).
     * Email verification uses `?token=` on a route without this middleware.
     */
    private function stripQueryStringApiTokens(): void
    {
        if (!array_key_exists('ms3_token', $_GET)) {
            return;
        }

        unset($_GET['ms3_token'], $_REQUEST['ms3_token']);
    }

    /**
     * Check if route is public
     *
     * @param string $uri Request URI (not used, kept for compatibility)
     * @return bool
     */
    private function isPublicRoute(string $uri): bool
    {
        // Get route from request parameters (api.php?route=/api/v1/...)
        $route = $_REQUEST['route'] ?? '';

        // If route is empty, try to extract from URI
        if (empty($route)) {
            $path = parse_url($uri, PHP_URL_PATH);
            // Remove api.php from path beginning if present
            $route = preg_replace('#^/assets/components/minishop3/api\.php#', '', $path);
        }

        $route = $this->normalizePublicPath((string) $route);

        foreach ($this->publicRoutes as $publicRoute) {
            if ($route === $publicRoute || str_starts_with($route, $publicRoute . '/')) {
                return true;
            }
        }

        foreach ($this->publicRoutePatterns as $pattern) {
            if (self::matchesSegmentPattern($route, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function normalizePublicPath(string $route): string
    {
        $qPos = strpos($route, '?');
        if ($qPos !== false) {
            $route = substr($route, 0, $qPos);
        }

        if ($route !== '/') {
            $route = rtrim($route, '/');
        }

        return $route;
    }

    private static function matchesSegmentPattern(string $path, string $pattern): bool
    {
        $regex = '#^' . str_replace('\\*', '[^/]+', preg_quote($pattern, '#')) . '$#';

        return (bool) preg_match($regex, $path);
    }

    /**
     * Add public route
     *
     * @param string $route Route
     * @return void
     */
    public function addPublicRoute(string $route): void
    {
        $this->publicRoutes[] = $route;
    }

    /**
     * Set list of public routes
     *
     * @param array $routes Array of routes
     * @return void
     */
    public function setPublicRoutes(array $routes): void
    {
        $this->publicRoutes = $routes;
    }
}
