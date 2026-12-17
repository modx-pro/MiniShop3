<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Unit\Middleware;

use MiniShop3\Middleware\RateLimitMiddleware;
use MiniShop3\Middleware\RequestIdentity;
use MiniShop3\Router\HttpStatus;
use MiniShop3\Router\Response;
use MiniShop3\Services\RateLimit\FileRateLimitStore;
use PHPUnit\Framework\TestCase;

final class RateLimitMiddlewareTest extends TestCase
{
    private string $storagePath;

    private FileRateLimitStore $store;

    protected function setUp(): void
    {
        $this->storagePath = sys_get_temp_dir() . '/ms3_rl_mw_' . bin2hex(random_bytes(8));
        mkdir($this->storagePath, 0777, true);
        $this->store = new FileRateLimitStore($this->storagePath, 60);

        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        unset(
            $_SERVER['HTTP_MS3TOKEN'],
            $_SERVER['HTTP_X_FORWARDED_FOR'],
            $_SERVER['HTTP_CF_CONNECTING_IP'],
        );
        unset($_REQUEST['ms3_token']);
    }

    protected function tearDown(): void
    {
        unset(
            $_SERVER['REQUEST_METHOD'],
            $_SERVER['HTTP_MS3TOKEN'],
            $_SERVER['HTTP_X_FORWARDED_FOR'],
            $_SERVER['HTTP_CF_CONNECTING_IP'],
            $_REQUEST['ms3_token'],
        );
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        foreach (glob($this->storagePath . '/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->storagePath)) {
            rmdir($this->storagePath);
        }
    }

    public function testAllowsRequestsUnderLimit(): void
    {
        $middleware = new RateLimitMiddleware(2, 60, $this->store);

        self::assertNull($middleware->handle([]));
        self::assertSame(1, $this->store->read($this->ipKey('127.0.0.1'))['attempts']);
    }

    public function testReturns429WhenLimitExceeded(): void
    {
        $middleware = new RateLimitMiddleware(1, 60, $this->store);

        self::assertNull($middleware->handle([]));

        $response = $middleware->handle([]);
        self::assertInstanceOf(Response::class, $response);
        self::assertSame(HttpStatus::TOO_MANY_REQUESTS, $response->getStatusCode());
    }

    /**
     * #576/#1136: a raw client header must not move the request to a fresh bucket.
     */
    public function testUnverifiedMs3TokenHeadersShareIpBucket(): void
    {
        $middleware = new RateLimitMiddleware(2, 60, $this->store);

        $_SERVER['HTTP_MS3TOKEN'] = 'token-aaa';
        self::assertNull($middleware->handle([]));

        $_SERVER['HTTP_MS3TOKEN'] = 'token-bbb';
        self::assertNull($middleware->handle([]));

        self::assertSame(2, $this->store->read($this->ipKey('127.0.0.1'))['attempts']);

        $response = $middleware->handle([]);
        self::assertInstanceOf(Response::class, $response);
        self::assertSame(HttpStatus::TOO_MANY_REQUESTS, $response->getStatusCode());
    }

    public function testVerifiedCustomerGetsOwnBucket(): void
    {
        $identity = new RequestIdentity();
        $middleware = new RateLimitMiddleware(1, 60, $this->store, [], $identity);

        $identity->markVerified(42);
        self::assertNull($middleware->handle([]));
        self::assertInstanceOf(Response::class, $middleware->handle([]));

        $identity->markVerified(43);
        self::assertNull($middleware->handle([]));

        self::assertSame(2, $this->store->read($this->customerKey(42))['attempts']);
        self::assertSame(1, $this->store->read($this->customerKey(43))['attempts']);
        self::assertSame(0, $this->store->read($this->ipKey('127.0.0.1'))['attempts']);
    }

    public function testTrustedProxyUsesForwardedFor(): void
    {
        $_SERVER['REMOTE_ADDR'] = '10.0.0.5';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';

        $middleware = new RateLimitMiddleware(2, 60, $this->store, ['10.0.0.5']);
        self::assertNull($middleware->handle([]));

        self::assertSame(1, $this->store->read($this->ipKey('203.0.113.9'))['attempts']);
        self::assertSame(0, $this->store->read($this->ipKey('10.0.0.5'))['attempts']);
    }

    public function testTrustedProxySettingStringIsParsed(): void
    {
        $_SERVER['REMOTE_ADDR'] = '10.0.0.5';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';

        $middleware = new RateLimitMiddleware(2, 60, $this->store, '10.0.0.0/8, 192.168.0.1');
        self::assertNull($middleware->handle([]));

        self::assertSame(1, $this->store->read($this->ipKey('203.0.113.9'))['attempts']);
    }

    public function testUntrustedProxyIgnoresForwardedFor(): void
    {
        $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';

        $middleware = new RateLimitMiddleware(2, 60, $this->store, ['10.0.0.5']);
        self::assertNull($middleware->handle([]));

        self::assertSame(1, $this->store->read($this->ipKey('192.0.2.10'))['attempts']);
        self::assertSame(0, $this->store->read($this->ipKey('203.0.113.9'))['attempts']);
    }

    public function testTrustedProxyChainSkipsTrustedHops(): void
    {
        $_SERVER['REMOTE_ADDR'] = '10.0.0.5';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.1, 10.0.0.5';

        $middleware = new RateLimitMiddleware(2, 60, $this->store, ['10.0.0.5']);
        self::assertNull($middleware->handle([]));

        self::assertSame(1, $this->store->read($this->ipKey('198.51.100.1'))['attempts']);
    }

    public function testTrustedProxyCidrRange(): void
    {
        $_SERVER['REMOTE_ADDR'] = '10.1.2.3';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';

        $middleware = new RateLimitMiddleware(2, 60, $this->store, ['10.0.0.0/8']);
        self::assertNull($middleware->handle([]));

        self::assertSame(1, $this->store->read($this->ipKey('203.0.113.9'))['attempts']);
    }

    public function testTrustedProxyIpv6CidrRange(): void
    {
        $_SERVER['REMOTE_ADDR'] = '2a06:98c0::1';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '2001:4860::1';

        $middleware = new RateLimitMiddleware(2, 60, $this->store, ['2a06:98c0::/29']);
        self::assertNull($middleware->handle([]));

        self::assertSame(1, $this->store->read($this->ipKey('2001:4860::1'))['attempts']);
    }

    public function testMappedIpv6PeerMatchesIpv4TrustedRange(): void
    {
        $_SERVER['REMOTE_ADDR'] = '::ffff:10.0.0.5';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';

        $middleware = new RateLimitMiddleware(2, 60, $this->store, ['10.0.0.0/8']);
        self::assertNull($middleware->handle([]));

        self::assertSame(1, $this->store->read($this->ipKey('203.0.113.9'))['attempts']);
    }

    public function testForwardedForPortAndBracketsAreNormalized(): void
    {
        $_SERVER['REMOTE_ADDR'] = '10.0.0.5';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9:41234';

        $middleware = new RateLimitMiddleware(2, 60, $this->store, ['10.0.0.5']);
        self::assertNull($middleware->handle([]));

        self::assertSame(1, $this->store->read($this->ipKey('203.0.113.9'))['attempts']);

        $_SERVER['HTTP_X_FORWARDED_FOR'] = '[2001:db8::1]:443';
        $middleware = new RateLimitMiddleware(2, 60, $this->store, ['10.0.0.5']);
        self::assertNull($middleware->handle([]));

        self::assertSame(1, $this->store->read($this->ipKey('2001:db8::1'))['attempts']);
    }

    public function testMalformedRightmostForwardedForFallsBackToRemoteAddr(): void
    {
        $_SERVER['REMOTE_ADDR'] = '10.0.0.5';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9, unknown';

        $middleware = new RateLimitMiddleware(2, 60, $this->store, ['10.0.0.5']);
        self::assertNull($middleware->handle([]));

        self::assertSame(1, $this->store->read($this->ipKey('10.0.0.5'))['attempts']);
        self::assertSame(0, $this->store->read($this->ipKey('203.0.113.9'))['attempts']);
    }

    public function testMalformedMiddleForwardedForFailsClosed(): void
    {
        $_SERVER['REMOTE_ADDR'] = '10.0.0.5';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.1, unknown, 10.0.0.5';

        $middleware = new RateLimitMiddleware(2, 60, $this->store, ['10.0.0.5']);
        self::assertNull($middleware->handle([]));

        self::assertSame(1, $this->store->read($this->ipKey('10.0.0.5'))['attempts']);
        self::assertSame(0, $this->store->read($this->ipKey('198.51.100.1'))['attempts']);
    }

    public function testMalformedLeftOfClientIsIgnored(): void
    {
        $_SERVER['REMOTE_ADDR'] = '10.0.0.5';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = 'garbage, 203.0.113.9';

        $middleware = new RateLimitMiddleware(2, 60, $this->store, ['10.0.0.5']);
        self::assertNull($middleware->handle([]));

        self::assertSame(1, $this->store->read($this->ipKey('203.0.113.9'))['attempts']);
        self::assertSame(0, $this->store->read($this->ipKey('10.0.0.5'))['attempts']);
    }

    public function testQuotedAndZoneForwardedForAreNormalized(): void
    {
        $_SERVER['REMOTE_ADDR'] = '10.0.0.5';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '"203.0.113.9"';

        $middleware = new RateLimitMiddleware(2, 60, $this->store, ['10.0.0.5']);
        self::assertNull($middleware->handle([]));
        self::assertSame(1, $this->store->read($this->ipKey('203.0.113.9'))['attempts']);

        $_SERVER['HTTP_X_FORWARDED_FOR'] = 'fe80::1%eth0';
        self::assertNull($middleware->handle([]));
        self::assertSame(1, $this->store->read($this->ipKey('fe80::1'))['attempts']);
    }

    public function testTrustedProxyWithoutForwardedForUsesRemoteAddr(): void
    {
        $_SERVER['REMOTE_ADDR'] = '10.0.0.5';

        $middleware = new RateLimitMiddleware(2, 60, $this->store, ['10.0.0.5']);
        self::assertNull($middleware->handle([]));

        self::assertSame(1, $this->store->read($this->ipKey('10.0.0.5'))['attempts']);
    }

    public function testMappedIpv4ClientIsCanonicalized(): void
    {
        $_SERVER['REMOTE_ADDR'] = '::ffff:127.0.0.1';

        $middleware = new RateLimitMiddleware(2, 60, $this->store);
        self::assertNull($middleware->handle([]));

        self::assertSame(1, $this->store->read($this->ipKey('127.0.0.1'))['attempts']);
    }

    public function testMappedIpv4CidrRangeMatches(): void
    {
        $_SERVER['REMOTE_ADDR'] = '::ffff:10.0.0.5';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';

        $middleware = new RateLimitMiddleware(2, 60, $this->store, ['::ffff:10.0.0.0/104']);
        self::assertNull($middleware->handle([]));

        self::assertSame(1, $this->store->read($this->ipKey('203.0.113.9'))['attempts']);
    }

    public function testLoopbackIpv6DoesNotMatchIpv4TrustedRange(): void
    {
        $_SERVER['REMOTE_ADDR'] = '::1';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';

        $middleware = new RateLimitMiddleware(2, 60, $this->store, ['0.0.0.0/8']);
        self::assertNull($middleware->handle([]));

        self::assertSame(1, $this->store->read($this->ipKey('::1'))['attempts']);
        self::assertSame(0, $this->store->read($this->ipKey('203.0.113.9'))['attempts']);
    }

    public function testCloudflareConnectingIpIsIgnored(): void
    {
        $_SERVER['REMOTE_ADDR'] = '10.0.0.5';
        $_SERVER['HTTP_CF_CONNECTING_IP'] = '203.0.113.7';

        $middleware = new RateLimitMiddleware(2, 60, $this->store, ['10.0.0.5']);
        self::assertNull($middleware->handle([]));

        self::assertSame(1, $this->store->read($this->ipKey('10.0.0.5'))['attempts']);
        self::assertSame(0, $this->store->read($this->ipKey('203.0.113.7'))['attempts']);
    }

    public function testReadAndWriteRequestsUseSeparateBuckets(): void
    {
        $middleware = new RateLimitMiddleware(1, 60, $this->store);

        $_SERVER['REQUEST_METHOD'] = 'GET';
        self::assertNull($middleware->handle([]));

        $_SERVER['REQUEST_METHOD'] = 'POST';
        self::assertNull($middleware->handle([]));

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $response = $middleware->handle([]);
        self::assertInstanceOf(Response::class, $response);
        self::assertSame(HttpStatus::TOO_MANY_REQUESTS, $response->getStatusCode());

        self::assertSame(2, $this->store->read($this->ipKey('127.0.0.1', 'read'))['attempts']);
        self::assertSame(1, $this->store->read($this->ipKey('127.0.0.1', 'write'))['attempts']);
    }

    public function testOptionsPreflightDoesNotConsumeQuota(): void
    {
        $middleware = new RateLimitMiddleware(1, 60, $this->store);

        $_SERVER['REQUEST_METHOD'] = 'OPTIONS';
        self::assertNull($middleware->handle([]));
        self::assertNull($middleware->handle([]));

        self::assertSame(0, $this->store->read($this->ipKey('127.0.0.1', 'read'))['attempts']);
        self::assertSame(0, $this->store->read($this->ipKey('127.0.0.1', 'write'))['attempts']);

        $_SERVER['REQUEST_METHOD'] = 'GET';
        self::assertNull($middleware->handle([]));
        self::assertSame(1, $this->store->read($this->ipKey('127.0.0.1', 'read'))['attempts']);
    }

    private function ipKey(string $ip, string $bucket = 'write'): string
    {
        return 'rate_limit:ip:' . md5($ip) . ':' . $bucket;
    }

    private function customerKey(int $customerId, string $bucket = 'write'): string
    {
        return 'rate_limit:customer:' . md5((string) $customerId) . ':' . $bucket;
    }
}
