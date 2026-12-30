<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Unit\Services;

use MiniShop3\Services\TokenService;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/stubs/ModxStub.php';

final class TokenServiceEmptyCacheTest extends TestCase
{
    public function testGetSnippetDataReturnsNullForCorruptedEmptyCache(): void
    {
        $modx = new class extends modX {
            public ?object $cacheManager = null;

            public function __construct()
            {
                parent::__construct();
                // Simulate xPDO reading an empty cache file: include returns int 1.
                $this->cacheManager = new class {
                    public function get(string $key, array $options = []): mixed
                    {
                        return 1;
                    }
                };
            }

            public function getOption(string $key, $options = null, $default = null): mixed
            {
                return $default;
            }

            public function log($level, $message): void
            {
            }
        };

        $service = new TokenService($modx);

        self::assertNull($service->getSnippetData('any-token'));
    }

    public function testGetSnippetDataReturnsArrayForValidCache(): void
    {
        $payload = ['snippet' => 'msCart', 'tpl' => 'tb'];

        $modxWithPayload = new class ($payload) extends modX {
            public ?object $cacheManager = null;

            public function __construct(array $payload)
            {
                parent::__construct();
                $this->cacheManager = new class ($payload) {
                    /** @var array<string, mixed> */
                    private array $data;

                    public function __construct(array $data)
                    {
                        $this->data = $data;
                    }

                    public function get(string $key, array $options = []): mixed
                    {
                        return $this->data;
                    }
                };
            }

            public function getOption(string $key, $options = null, $default = null): mixed
            {
                return $default;
            }

            public function log($level, $message): void
            {
            }
        };

        $service = new TokenService($modxWithPayload);

        self::assertSame($payload, $service->getSnippetData('any-token'));
    }
}