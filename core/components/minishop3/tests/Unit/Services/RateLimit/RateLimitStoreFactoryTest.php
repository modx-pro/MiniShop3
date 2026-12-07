<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Unit\Services\RateLimit;

use MiniShop3\Services\RateLimit\FileRateLimitStore;
use MiniShop3\Services\RateLimit\RateLimitStoreFactory;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

final class RateLimitStoreFactoryTest extends TestCase
{
    public function testFromModxDefaultsToCoreCachePath(): void
    {
        $modx = $this->createModxMock([
            'ms3_rate_limit_decay_seconds' => 60,
            'ms3_rate_limit_store' => 'file',
            'ms3_rate_limit_storage_path' => '',
            'core_path' => '/var/www/core/',
        ]);

        $store = RateLimitStoreFactory::fromModx($modx);

        self::assertInstanceOf(FileRateLimitStore::class, $store);
        self::assertSame('/var/www/core/cache', $this->storagePathOf($store));
    }

    public function testFromModxUsesExplicitStoragePath(): void
    {
        $modx = $this->createModxMock([
            'ms3_rate_limit_decay_seconds' => 60,
            'ms3_rate_limit_store' => 'file',
            'ms3_rate_limit_storage_path' => '/tmp/custom-rl',
            'core_path' => '/var/www/core/',
        ]);

        $store = RateLimitStoreFactory::fromModx($modx);

        self::assertInstanceOf(FileRateLimitStore::class, $store);
        self::assertSame('/tmp/custom-rl', $this->storagePathOf($store));
    }

    /**
     * @param array<string, mixed> $optionsMap
     */
    private function createModxMock(array $optionsMap): modX
    {
        $modx = $this->getMockBuilder(modX::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getOption', 'log'])
            ->getMock();

        $modx->method('getOption')->willReturnCallback(
            static function (string $key, $options = null, $default = null) use ($optionsMap) {
                return array_key_exists($key, $optionsMap) ? $optionsMap[$key] : $default;
            }
        );

        return $modx;
    }

    private function storagePathOf(FileRateLimitStore $store): string
    {
        $ref = new \ReflectionProperty(FileRateLimitStore::class, 'storagePath');
        $ref->setAccessible(true);

        return (string) $ref->getValue($store);
    }
}
