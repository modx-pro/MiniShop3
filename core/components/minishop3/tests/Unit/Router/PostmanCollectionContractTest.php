<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Unit\Router;

use MiniShop3\Router\Router;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/tests/stubs/ModxStub.php';

/**
 * Контракт: Postman-коллекция покрывает ровно все маршруты config/routes/web.php.
 *
 * Защита от расхождения между документацией/коллекцией и кодом: новый или удалённый
 * роут должен заставить обновить tests/Postman/ и копию в Docs.
 */
final class PostmanCollectionContractTest extends TestCase
{
    private const COLLECTION = __DIR__ . '/../../Postman/MiniShop3-WebAPI.postman_collection.json';

    private const ENVIRONMENT = __DIR__ . '/../../Postman/MiniShop3-WebAPI.postman_environment.json';

    public function testCollectionCoversEveryWebRoute(): void
    {
        $expected = $this->routerRouteKeys();

        self::assertNotEmpty($expected, 'web.php must register routes');

        $actual = $this->collectionRouteKeys();
        self::assertNotEmpty($actual, 'Postman collection must contain requests');

        self::assertEqualsCanonicalizing(
            array_keys($expected),
            array_keys($actual),
            'Postman collection and config/routes/web.php must expose the same method/path pairs'
        );
    }

    public function testCollectionUsesApiPhpEntryPoint(): void
    {
        foreach ($this->collectionItems() as $item) {
            $raw = (string) ($item['request']['url']['raw'] ?? '');
            self::assertStringStartsWith('{{baseUrl}}?route=/api/v1/', $raw);
            self::assertMatchesRegularExpression('/[?&]route=[^&]+/', $raw);
        }
    }

    public function testEnvironmentContainsNoSecrets(): void
    {
        $values = $this->readJson(self::ENVIRONMENT)['values'] ?? null;
        self::assertIsArray($values);

        $blankKeys = ['token', 'tokenExpiresAt', 'customerId', 'productKey', 'addressHash', 'resetToken', 'verificationToken', 'webhookSignature'];

        foreach ($values as $entry) {
            self::assertIsArray($entry);
            $key = (string) ($entry['key'] ?? '');
            self::assertNotSame('', $key, 'environment entries must have a key');
            self::assertDoesNotMatchRegularExpression(
                '/(password|secret|api[_-]?key|authorization)/i',
                $key,
                'environment must not carry credentials'
            );

            if (in_array($key, $blankKeys, true)) {
                self::assertSame('', (string) ($entry['value'] ?? ''), "{$key} must be empty in the committed environment");
            }
        }
    }

    public function testCollectionSchemaIsPostmanV21(): void
    {
        $schema = (string) ($this->readJson(self::COLLECTION)['info']['schema'] ?? '');
        self::assertSame(
            'https://schema.getpostman.com/json/collection/v2.1.0/collection.json',
            $schema
        );
    }

    /**
     * @return array<string, string> normalized "METHOD:/api/v1/..." => raw route key
     */
    private function routerRouteKeys(): array
    {
        $componentPath = dirname(__DIR__, 3) . '/';
        $corePath = dirname($componentPath, 2) . '/';

        $router = new Router(new \MODX\Revolution\modX());
        $router->loadWebRoutes($componentPath, $corePath);

        $property = new \ReflectionProperty(Router::class, 'routes');
        $routes = $property->getValue($router);
        self::assertIsArray($routes);

        $result = [];
        foreach ($routes as $key => $route) {
            $method = explode(':', (string) $key, 2)[0];
            $path = self::normalizePath((string) $route['pattern']);
            $result[$method . ':' . $path] = (string) $key;
        }

        ksort($result);

        return $result;
    }

    /**
     * @return array<string, string> normalized "METHOD:/api/v1/..." => request name
     */
    private function collectionRouteKeys(): array
    {
        $result = [];
        foreach ($this->collectionItems() as $item) {
            $raw = (string) ($item['request']['url']['raw'] ?? '');
            if (preg_match('/[?&]route=([^&]+)/', $raw, $m) !== 1) {
                continue;
            }

            $method = strtoupper((string) ($item['request']['method'] ?? ''));
            $path = self::normalizePath(rawurldecode($m[1]));
            $result[$method . ':' . $path] = (string) ($item['name'] ?? '');
        }

        ksort($result);

        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collectionItems(): array
    {
        $items = $this->readJson(self::COLLECTION)['item'] ?? null;
        self::assertIsArray($items);

        $result = [];
        $walk = static function (array $nodes) use (&$walk, &$result): void {
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                if (isset($node['request'])) {
                    $result[] = $node;
                    continue;
                }
                if (isset($node['item']) && is_array($node['item'])) {
                    $walk($node['item']);
                }
            }
        };
        $walk($items);

        return $result;
    }

    private static function normalizePath(string $path): string
    {
        // Postman uses {{variable}} placeholders, FastRoute uses {name}: both are one segment.
        $path = preg_replace('/\{\{[^}]+\}\}/', '{id}', $path) ?? $path;
        $path = preg_replace('/\{[^}]+\}/', '{id}', $path) ?? $path;

        return rtrim($path, '/');
    }

    /**
     * @return array<string, mixed>
     */
    private function readJson(string $path): array
    {
        self::assertFileExists($path);
        $contents = file_get_contents($path);
        self::assertIsString($contents);
        $data = json_decode($contents, true);
        self::assertIsArray($data, "{$path} must be valid JSON");

        return $data;
    }
}
