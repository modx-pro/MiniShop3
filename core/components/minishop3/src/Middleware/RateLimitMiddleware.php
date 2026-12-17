<?php

namespace MiniShop3\Middleware;

use MiniShop3\Router\Middleware\MiddlewareInterface;
use MiniShop3\Router\ApiErrorCode;
use MiniShop3\Router\HttpStatus;
use MiniShop3\Router\Response;
use MiniShop3\Services\RateLimit\FileRateLimitStore;
use MiniShop3\Services\RateLimit\RateLimitStoreInterface;
use MiniShop3\Utils\IpRange;

/**
 * Middleware for request rate limiting
 *
 * Protection against DDoS attacks and API abuse.
 * Storage backend is pluggable (file by default, optional Redis/Memcached).
 *
 * The bucket is chosen by identity, not by a client header (#1136):
 * a validated customer token → customer id, everything else → client IP
 * (trusted-proxy aware, read/write counters separate).
 */
class RateLimitMiddleware implements MiddlewareInterface
{
    /** @var int Maximum number of requests */
    private int $maxAttempts;

    /** @var int Time period in seconds */
    private int $decaySeconds;

    private RateLimitStoreInterface $store;

    /** @var list<string> IPs and CIDR ranges allowed to set forwarding headers */
    private array $trustedProxies;

    private RequestIdentity $identity;

    /**
     * @param int $maxAttempts Maximum number of requests (default 60)
     * @param int $decaySeconds Time period in seconds (default 60 - 1 minute)
     * @param RateLimitStoreInterface|null $store Storage backend (default: file in sys_get_temp_dir())
     * @param string|list<string> $trustedProxies Proxies allowed to set X-Forwarded-For
     * @param RequestIdentity|null $identity Identity filled by TokenMiddleware
     */
    public function __construct(
        int $maxAttempts = 60,
        int $decaySeconds = 60,
        ?RateLimitStoreInterface $store = null,
        string|array $trustedProxies = [],
        ?RequestIdentity $identity = null,
    ) {
        $this->maxAttempts = $maxAttempts;
        $this->decaySeconds = $decaySeconds;
        $this->store = $store ?? new FileRateLimitStore(sys_get_temp_dir(), $decaySeconds);
        $this->trustedProxies = $this->normalizeTrustedProxies($trustedProxies);
        $this->identity = $identity ?? new RequestIdentity();
    }

    /**
     * Handle request
     *
     * @param array $params URL parameters from router
     * @return Response|null Return Response to stop execution, or null to continue
     */
    public function handle(array $params)
    {
        // CORS preflight must not consume rate-limit quota (#634).
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
            return null;
        }

        $key = $this->resolveRequestKey();

        $state = $this->store->read($key);

        if (time() >= $state['reset_at']) {
            $this->store->reset($key);
        }

        $state = $this->store->increment($key, $this->decaySeconds);

        if ($state['attempts'] > $this->maxAttempts) {
            $retryAfter = max(0, $state['reset_at'] - time());
            header("Retry-After: $retryAfter");

            return Response::errorWithCode(
                ApiErrorCode::RATE_LIMITED,
                'ms3_err_rate_limit',
                HttpStatus::TOO_MANY_REQUESTS
            );
        }

        $this->setRateLimitHeaders($state['attempts'], $state['reset_at']);

        return null;
    }

    /**
     * Bucket key.
     *
     * Only a customer token validated by TokenMiddleware selects a non-IP bucket,
     * and by customer id, so token rotation keeps the same budget. Guest and
     * anonymous traffic stays on the client IP bucket: guest tokens are freely
     * mintable and would give a fresh bucket per rotation (#1136 review).
     *
     * A raw MS3TOKEN header never reaches the bucket directly (#576).
     * Read (GET/HEAD) and write requests use separate counters so catalog
     * browsing does not spend the cart/order quota.
     */
    private function resolveRequestKey(): string
    {
        $bucket = $this->isReadRequest() ? 'read' : 'write';

        $customerId = $this->identity->getCustomerId();
        if ($customerId > 0) {
            // Hashed: counter files live in a shared temp/cache directory.
            return 'rate_limit:customer:' . md5((string) $customerId) . ':' . $bucket;
        }

        return 'rate_limit:ip:' . md5($this->canonicalIp($this->resolveClientIp())) . ':' . $bucket;
    }

    /**
     * One canonical spelling per address so ::ffff:1.2.3.4 and 1.2.3.4 do not
     * split one client into two buckets.
     */
    private function canonicalIp(string $ip): string
    {
        $ip = IpRange::normalizeMappedIpv4($ip);
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return $ip;
        }

        return inet_ntop($packed) ?: $ip;
    }

    private function isReadRequest(): bool
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        return $method === 'GET' || $method === 'HEAD';
    }

    /**
     * Real client IP. X-Forwarded-For is honoured only when the direct peer is a
     * configured trusted proxy, otherwise any client could spoof it.
     */
    private function resolveClientIp(): string
    {
        $remoteAddr = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        if ($remoteAddr === '') {
            return 'unknown';
        }

        if (!$this->isTrustedProxy($remoteAddr)) {
            return $remoteAddr;
        }

        $clientIp = $this->forwardedClientIp();

        return $clientIp ?? $remoteAddr;
    }

    /**
     * Client address from X-Forwarded-For, walking right to left.
     *
     * Trusted hops are skipped. The first untrusted valid address is the client.
     * A malformed hop encountered before that fails closed (null): we cannot
     * tell which entries a proxy appended. Malformed entries left of the client
     * are ignored, since they were never consulted.
     */
    private function forwardedClientIp(): ?string
    {
        $header = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
        if ($header === '') {
            return null;
        }

        $parts = explode(',', $header);
        for ($i = count($parts) - 1; $i >= 0; $i--) {
            $candidate = $this->normalizeForwardedAddress($parts[$i]);
            if ($candidate === null) {
                return null;
            }

            if (!$this->isTrustedProxy($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Accepts plain addresses plus the shapes proxies actually emit:
     * `1.2.3.4:443`, `[2001:db8::1]:443`, quoted values and IPv6 zone ids.
     */
    private function normalizeForwardedAddress(string $value): ?string
    {
        $value = trim($value, " \t\n\r\0\x0B\"");

        if ($value === '') {
            return null;
        }

        if (preg_match('/^\[([^\]]+)](?::\d+)?$/', $value, $matches) === 1) {
            $value = $matches[1];
        } elseif (substr_count($value, ':') === 1) {
            [$host, $port] = explode(':', $value, 2);
            if ($port !== '' && ctype_digit($port)) {
                $value = $host;
            }
        }

        $zone = strpos($value, '%');
        if ($zone !== false) {
            $value = substr($value, 0, $zone);
        }

        return filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : null;
    }

    private function isTrustedProxy(string $ip): bool
    {
        if ($ip === '' || $this->trustedProxies === []) {
            return false;
        }

        foreach ($this->trustedProxies as $range) {
            if (IpRange::matches($ip, $range)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string|array $trustedProxies Comma-separated setting value or a list
     * @return list<string>
     */
    private function normalizeTrustedProxies(string|array $trustedProxies): array
    {
        $items = is_string($trustedProxies) ? explode(',', $trustedProxies) : $trustedProxies;

        $normalized = [];
        foreach ($items as $item) {
            $item = trim((string) $item);
            if ($item !== '') {
                $normalized[] = $item;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Set rate limit headers
     */
    private function setRateLimitHeaders(int $attempts, int $resetTime): void
    {
        header('X-RateLimit-Limit: ' . $this->maxAttempts);
        header('X-RateLimit-Remaining: ' . max(0, $this->maxAttempts - $attempts));
        header('X-RateLimit-Reset: ' . $resetTime);
    }
}
