<?php

/**
 * msProducts must delegate category scope to pdoTools only when it supports
 * msCategoryMember EXISTS, keeping the legacy service fallback otherwise.
 *
 * Run: php tests/MsProductsCategoryScopeCapabilityTest.php
 */

declare(strict_types=1);

namespace ModxPro\PdoTools {
    class Fetch
    {
        public array $config = [];

        public function addTime(...$args): void
        {
        }

        public function setConfig(array $config, bool $merge = true): void
        {
            $this->config = $config;
        }

        public function run(): array
        {
            return [];
        }
    }
}

namespace MiniShop3 {
    class MiniShop3
    {
        public function initialize(string $context): void
        {
        }

        public function loadMap(): void
        {
        }
    }
}

namespace MiniShop3\Services\Category {
    class CategoryProductMenuindexService
    {
        public const MEMBER_JOIN_ALIAS = 'CategoryMember';

        public static function sortbyRefersToMenuindex($sortby): bool
        {
            return false;
        }
    }
}

namespace MiniShop3\Services\Catalog {
    class CatalogSortbyQualifier
    {
        public static function qualifyUnaliasedResourceFields(...$args)
        {
            return $args[0];
        }

        public static function tableAliasesFromJoins(...$args): array
        {
            return [];
        }
    }

    class CatalogResourceGroupVisibility
    {
        public function __construct($modx)
        {
        }

        public function buildWhereFragmentForRequest(string $alias): ?string
        {
            return null;
        }
    }
}

namespace {
    use MiniShop3\MiniShop3;
    use ModxPro\PdoTools\Fetch;

    final class LegacyPdoFetchStub extends Fetch
    {
    }

    final class CategoryMemberExistsPdoFetchStub extends Fetch
    {
        public function supportsCategoryMemberExists(array $where = []): bool
        {
            return !array_key_exists('msProduct.parent:>', $where);
        }
    }

    final class CategoryProductScopeServiceStub
    {
        public const WHERE_SENTINEL = 'CATEGORY_SCOPE_SENTINEL';

        public array $resolveCalls = [];
        public array $whereCalls = [];

        public function resolveCategoryIdsFromParents(string $parents, int $depth): array
        {
            $this->resolveCalls[] = [$parents, $depth];

            return [10, 11];
        }

        public function buildMsProductsWhereForCategories(array $categoryIds): string
        {
            $this->whereCalls[] = $categoryIds;

            return self::WHERE_SENTINEL;
        }
    }

    $snippetPath = __DIR__ . '/../elements/snippets/ms3_products.php';
    $fail = static function (string $message): never {
        fwrite(STDERR, "FAIL MsProductsCategoryScopeCapabilityTest: {$message}\n");
        exit(1);
    };
    $assertSame = static function ($expected, $actual, string $case) use ($fail): void {
        if ($actual !== $expected) {
            $fail($case . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    };

    $runSnippet = static function (Fetch $pdoFetch, array $extraProperties = []) use ($snippetPath): array {
        $scope = new CategoryProductScopeServiceStub();
        $ms3 = new MiniShop3();
        $services = new class ($ms3, $pdoFetch, $scope) {
            public function __construct(
                private MiniShop3 $ms3,
                private Fetch $pdoFetch,
                private CategoryProductScopeServiceStub $scope
            ) {
            }

            public function has(string $key): bool
            {
                return in_array($key, ['ms3', 'ms3_category_product_scope', Fetch::class], true);
            }

            public function get(string $key): object
            {
                return match ($key) {
                    'ms3' => $this->ms3,
                    'ms3_category_product_scope' => $this->scope,
                    Fetch::class => $this->pdoFetch,
                    default => throw new RuntimeException("Unexpected service {$key}"),
                };
            }
        };
        $modx = new class ($services) {
            public object $context;
            public object $resource;
            public object $lexicon;
            public object $user;

            public function __construct(public object $services)
            {
                $this->context = (object) ['key' => 'web'];
                $this->resource = (object) ['id' => 10];
                $this->lexicon = new class {
                    public function load(...$args): void
                    {
                    }
                };
                $this->user = new class {
                    public function hasSessionContext(string $context): bool
                    {
                        return false;
                    }
                };
            }

            public function getSelectColumns(...$args): string
            {
                return '`msProduct`.`id`';
            }

            public function getFields(...$args): array
            {
                return ['id'];
            }

            public function getOption($key, $options = null, $default = null)
            {
                return $default;
            }

            public function log(...$args): void
            {
            }
        };
        $scriptProperties = array_merge([
            'parents' => '10',
            'depth' => 5,
            'return' => 'data',
        ], $extraProperties);
        $parents = $scriptProperties['parents'];

        include $snippetPath;

        return [$pdoFetch->config, $scope];
    };

    [$legacyConfig, $legacyScope] = $runSnippet(new LegacyPdoFetchStub());
    $assertSame([['10', 5]], $legacyScope->resolveCalls, 'legacy pdoTools resolves scope via service');
    $assertSame([[10, 11]], $legacyScope->whereCalls, 'legacy pdoTools builds scope WHERE via service');
    $assertSame(0, $legacyConfig['parents'] ?? null, 'legacy pdoTools receives disabled parents');
    $assertSame(
        true,
        in_array(CategoryProductScopeServiceStub::WHERE_SENTINEL, $legacyConfig['where'] ?? [], true),
        'legacy pdoTools receives service WHERE'
    );

    [$capableConfig, $capableScope] = $runSnippet(new CategoryMemberExistsPdoFetchStub());
    $assertSame([], $capableScope->resolveCalls, 'capable pdoTools skips service category resolution');
    $assertSame([], $capableScope->whereCalls, 'capable pdoTools skips service WHERE');
    $assertSame('10', $capableConfig['parents'] ?? null, 'capable pdoTools receives original parents');
    $assertSame(
        false,
        in_array(CategoryProductScopeServiceStub::WHERE_SENTINEL, $capableConfig['where'] ?? [], true),
        'capable pdoTools owns category scope'
    );

    [$customWhereConfig, $customWhereScope] = $runSnippet(
        new CategoryMemberExistsPdoFetchStub(),
        ['where' => ['msProduct.parent:>' => 0]]
    );
    $assertSame([['10', 5]], $customWhereScope->resolveCalls, 'existing parent WHERE keeps legacy category scope');
    $assertSame([[10, 11]], $customWhereScope->whereCalls, 'existing parent WHERE builds service category scope');
    $assertSame(0, $customWhereConfig['parents'] ?? null, 'existing parent WHERE disables core parents');
    $assertSame(0, $customWhereConfig['where']['msProduct.parent:>'] ?? null, 'custom parent WHERE is preserved');
    $assertSame(
        true,
        in_array(CategoryProductScopeServiceStub::WHERE_SENTINEL, $customWhereConfig['where'] ?? [], true),
        'custom parent WHERE and category scope are combined'
    );

    fwrite(STDOUT, "OK MsProductsCategoryScopeCapabilityTest\n");
    exit(0);
}
