<?php

/**
 * Regression #1192: manual xPDO queries on msProduct must filter by class_key.
 *
 * newQuery() does not call addDerivativeCriteria(), so without an explicit
 * class_key nested msCategory resources and plain modResource documents were
 * returned as products and got rows in ms3_product_options. Also verifies the
 * cleanup migration removes already-written category rows without touching
 * product rows on case-sensitive collations.
 *
 * Run: php tests/OptionCategoryProductsClassKeyTest.php
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/xpdo_stub.php';
require dirname(__DIR__) . '/migrations/20270102120000_cleanup_category_product_options.php';

use MiniShop3\Model\msCategory;
use MiniShop3\Model\msCategoryMember;
use MiniShop3\Model\msProduct;
use MiniShop3\Services\Option\CaptionOverlayResolver;
use MiniShop3\Services\Option\OptionCategoryService;
use MiniShop3\Services\Option\ProductOptionLoader;
use Phinx\Db\Adapter\SQLiteAdapter;
use Symfony\Component\Console\Output\BufferedOutput;

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

$assertSame = static function (mixed $expected, mixed $actual, string $label) use ($fail): void {
    if ($actual !== $expected) {
        $fail(sprintf(
            "%s:\nexpected: %s\nactual:   %s",
            $label,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
};

final class OptionCategorySqliteXpdo extends \xPDO\xPDO
{
    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec(
            'CREATE TABLE site_content (id INTEGER PRIMARY KEY, parent INTEGER NOT NULL, class_key TEXT NOT NULL)'
        );
        $this->pdo->exec(
            'CREATE TABLE ms3_category_members (category_id INTEGER NOT NULL, product_id INTEGER NOT NULL)'
        );
        $this->pdo->exec(
            'CREATE TABLE ms3_product_options (product_id INTEGER NOT NULL, "key" TEXT NOT NULL, value TEXT NOT NULL)'
        );
    }

    /**
     * @param list<array{id: int, parent: int, class_key: string}> $rows
     */
    public function seedResources(array $rows): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO site_content (id, parent, class_key) VALUES (?, ?, ?)'
        );
        foreach ($rows as $row) {
            $stmt->execute([$row['id'], $row['parent'], $row['class_key']]);
        }
    }

    /**
     * @param list<array{category_id: int, product_id: int}> $rows
     */
    public function seedMembers(array $rows): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO ms3_category_members (category_id, product_id) VALUES (?, ?)'
        );
        foreach ($rows as $row) {
            $stmt->execute([$row['category_id'], $row['product_id']]);
        }
    }

    public function getTableName($className, $includeDb = false): string
    {
        return match ($className) {
            msCategoryMember::class => 'ms3_category_members',
            msCategory::class, msProduct::class => 'site_content',
            default => throw new \LogicException("Unexpected xPDO class: {$className}"),
        };
    }

    public function newQuery($class, $criteria = null, $cacheFlag = true): OptionCategorySqliteQuery
    {
        return new OptionCategorySqliteQuery($this->pdo, $this->getTableName($class), is_array($criteria) ? $criteria : []);
    }

    public function prepare($sql, $options = [])
    {
        return $this->pdo->prepare(str_replace('`', '"', (string) $sql));
    }

    public function log($level, $msg): void
    {
    }
}

final class OptionCategorySqliteQuery
{
    /** @var \PDOStatement|null */
    public $stmt;

    /** @var list<string> */
    private array $select = [];

    /** @var array<string, mixed> */
    private array $extraCriteria = [];

    public function __construct(
        private PDO $pdo,
        private string $table,
        private array $criteria
    ) {
    }

    public function select($columns): self
    {
        $this->select = array_map('trim', explode(',', (string) $columns));

        return $this;
    }

    public function where($criteria): self
    {
        foreach ((array) $criteria as $key => $value) {
            $this->extraCriteria[$key] = $value;
        }

        return $this;
    }

    public function prepare(): bool
    {
        $criteria = array_merge($this->criteria, $this->extraCriteria);
        $clauses = [];
        $params = [];

        foreach ($criteria as $key => $value) {
            if (str_ends_with($key, ':IN')) {
                $field = substr($key, 0, -3);
                $values = array_values((array) $value);
                $clauses[] = "`{$field}` IN (" . implode(',', array_fill(0, count($values), '?')) . ')';
                foreach ($values as $item) {
                    $params[] = $item;
                }
                continue;
            }
            $clauses[] = "`{$key}` = ?";
            $params[] = $value;
        }

        $columns = $this->select === [] ? '*' : implode(',', array_map(
            static fn(string $column): string => "`{$column}`",
            $this->select
        ));
        $sql = "SELECT {$columns} FROM `{$this->table}`";
        if ($clauses !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $clauses);
        }

        $this->stmt = $this->pdo->prepare(str_replace('`', '"', $sql));
        foreach ($params as $index => $param) {
            $this->stmt->bindValue($index + 1, $param);
        }

        return true;
    }
}

/**
 * SQLite-backed Phinx adapter that mirrors MODX's table_prefix handling and
 * translates MySQL backticks for SQLite so the real migration up()/down() runs.
 */
final class SqliteCleanupAdapter extends SQLiteAdapter
{
    /** @var list<string> */
    public array $executedSql = [];

    public function execute(string $sql, array $params = []): int
    {
        $this->executedSql[] = $sql;

        return parent::execute(str_replace('`', '"', $sql), $params);
    }

    public function hasTable(string $tableName): bool
    {
        return parent::hasTable((string) $this->getOption('table_prefix') . $tableName);
    }
}

$xpdo = new OptionCategorySqliteXpdo();
$xpdo->seedResources([
    ['id' => 10, 'parent' => 0, 'class_key' => msCategory::class],
    ['id' => 11, 'parent' => 10, 'class_key' => msProduct::class],
    ['id' => 12, 'parent' => 10, 'class_key' => msCategory::class],
    ['id' => 13, 'parent' => 10, 'class_key' => \MODX\Revolution\modResource::class],
    ['id' => 14, 'parent' => 10, 'class_key' => 'msProduct'],
    ['id' => 20, 'parent' => 99, 'class_key' => msProduct::class],
    ['id' => 21, 'parent' => 99, 'class_key' => msProduct::class],
]);
$xpdo->seedMembers([
    ['category_id' => 10, 'product_id' => 20],
    ['category_id' => 10, 'product_id' => 12],
]);

$categoryService = new OptionCategoryService($xpdo);
$ids = $categoryService->getProductsInCategory(10);
sort($ids);
$assertSame([11, 20], $ids, 'getProductsInCategory returns only msProduct resources');

$loader = new ProductOptionLoader($xpdo, new CaptionOverlayResolver($xpdo));
$prefetch = new ReflectionMethod(ProductOptionLoader::class, 'batchPrefetchProductCategoriesContexts');
$contexts = $prefetch->invoke($loader, [11, 12, 21]);

$assertSame([10], $contexts[11]['category_ids'], 'product parent category resolved');
$assertSame(10, $contexts[11]['parent_category_id'], 'product parent_category_id resolved');
$assertSame([], $contexts[12]['category_ids'], 'subcategory must not be treated as a product');
$assertSame(0, $contexts[12]['parent_category_id'], 'subcategory parent must not be treated as category');
$assertSame([99], $contexts[21]['category_ids'], 'second product parent category resolved');

// Cleanup migration through real Phinx up()/down() with prefix and case-sensitive LIKE.
$adapter = new SqliteCleanupAdapter(['name' => ':memory:', 'memory' => true, 'table_prefix' => 'pfx_']);
$adapter->connect();
$adapter->execute('PRAGMA case_sensitive_like = ON');
$adapter->execute(
    'CREATE TABLE "pfx_site_content" (id INTEGER PRIMARY KEY, class_key TEXT NOT NULL)'
);
$adapter->execute(
    'CREATE TABLE "pfx_ms3_product_options" (product_id INTEGER NOT NULL, "key" TEXT NOT NULL, value TEXT NOT NULL)'
);
$seedStmt = $adapter->getConnection()->prepare(
    'INSERT INTO "pfx_site_content" (id, class_key) VALUES (?, ?)'
);
foreach ([
    [10, msCategory::class],
    [11, msProduct::class],
    [12, msCategory::class],
    [13, \MODX\Revolution\modResource::class],
    [14, 'msProduct'],
    [20, msProduct::class],
] as [$id, $classKey]) {
    $seedStmt->execute([$id, $classKey]);
}
$optionStmt = $adapter->getConnection()->prepare(
    'INSERT INTO "pfx_ms3_product_options" (product_id, "key", value) VALUES (?, ?, ?)'
);
foreach ([
    [10, 'color', ''],
    [11, 'color', 'Red'],
    [12, 'color', ''],
    [13, 'color', ''],
    [14, 'color', 'Blue'],
    [20, 'color', ''],
    [999, 'color', ''],
] as [$productId, $key, $value]) {
    $optionStmt->execute([$productId, $key, $value]);
}

$remainingOptions = static function (SQLiteAdapter $adapter): array {
    $stmt = $adapter->getConnection()->query(
        'SELECT product_id FROM "pfx_ms3_product_options" ORDER BY product_id'
    );

    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
};

$output = new BufferedOutput();
$migration = new CleanupCategoryProductOptions('production', 20270102120000, null, $output);
$migration->setAdapter($adapter);
$migration->up();

if ($adapter->executedSql === []) {
    $fail('migration up() did not execute cleanup SQL');
}
$cleanupSql = $adapter->executedSql[count($adapter->executedSql) - 1];
if (!str_contains($cleanupSql, '`pfx_ms3_product_options`')
    || !str_contains($cleanupSql, '`pfx_site_content`')
    || !str_contains($cleanupSql, 'LOWER(`class_key`) NOT LIKE')) {
    $fail('cleanup SQL must use prefixed tables and case-normalized product check');
}
$assertSame(
    [11, 14, 20, 999],
    $remainingOptions($adapter),
    'cleanup deletes category/non-product rows, keeps FQCN, legacy and orphan rows'
);

$migration->up();
$assertSame([11, 14, 20, 999], $remainingOptions($adapter), 'cleanup up() is idempotent');

$migration->down();
if (!str_contains($output->fetch(), 'cannot be restored')) {
    $fail('migration down() should warn that deleted rows cannot be restored');
}

// Missing tables must make up() a safe no-op.
$emptyAdapter = new SqliteCleanupAdapter(['name' => ':memory:', 'memory' => true, 'table_prefix' => '']);
$emptyAdapter->connect();
$emptyMigration = new CleanupCategoryProductOptions('production', 20270102120000);
$emptyMigration->setAdapter($emptyAdapter);
$emptyMigration->up();
$emptyDeleteSql = array_filter(
    $emptyAdapter->executedSql,
    static fn(string $sql): bool => str_starts_with(ltrim($sql), 'DELETE')
);
$assertSame([], array_values($emptyDeleteSql), 'up() skips cleanup when tables are missing');

fwrite(STDOUT, "OK OptionCategoryProductsClassKeyTest\n");
exit(0);
