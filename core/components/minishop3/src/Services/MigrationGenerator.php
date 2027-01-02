<?php

namespace MiniShop3\Services;

use MiniShop3\Model\msExtraField;
use MODX\Revolution\modX;

class MigrationGenerator
{
    /**
     * Phinx versions are exactly 14 digits YmdHis (AbstractMigration::validateVersion).
     */
    private const VERSION_PATTERN = '/^\d{14}$/';

    private modX $modx;
    private string $migrationsPath;

    public function __construct(modX $modx)
    {
        $this->modx = $modx;
        // MODX_CORE_PATH is the site core/; fallback is this package root (…/components/minishop3).
        $this->migrationsPath = defined('MODX_CORE_PATH')
            ? rtrim((string) \MODX_CORE_PATH, '/\\') . '/components/minishop3/migrations/'
            : dirname(__DIR__, 2) . '/migrations/';
    }

    /**
     * Generate migration for adding column
     */
    public function generateAddColumnMigration(msExtraField $field): string
    {
        $version = $this->uniqueVersion();
        $className = $this->generateClassName('Add', $field);
        $fileName = $version . '_' . $this->toSnakeCase($className) . '.php';
        $filePath = $this->migrationsPath . $fileName;

        $template = $this->renderAddColumnTemplate($className, $field);

        $this->writeMigrationFile($filePath, $template);

        $this->modx->log(modX::LOG_LEVEL_INFO, "[MigrationGenerator] Created migration: {$fileName}");

        return $filePath;
    }

    /**
     * Generate migration for dropping column
     */
    public function generateDropColumnMigration(msExtraField $field): string
    {
        $version = $this->uniqueVersion();
        $className = $this->generateClassName('Drop', $field);
        $fileName = $version . '_' . $this->toSnakeCase($className) . '.php';
        $filePath = $this->migrationsPath . $fileName;

        $template = $this->renderDropColumnTemplate($className, $field);

        $this->writeMigrationFile($filePath, $template);

        $this->modx->log(modX::LOG_LEVEL_INFO, "[MigrationGenerator] Created migration: {$fileName}");

        return $filePath;
    }

    /**
     * Allocate a unique 14-digit Phinx version (Phinx requires a 14-digit
     * version string; values are allocated as real YmdHis dates).
     *
     * Auto-generated migration files are deleted right after they run, so a
     * same-second collision is not visible from the file list alone: the first
     * version is already recorded in the Phinx log. Both the files and the log
     * are checked, advancing the timestamp by whole seconds until free (#1193).
     *
     * @param string|null $start Internal/test seam: pinned YmdHis start; production callers pass null (current time).
     */
    public function uniqueVersion(?string $start = null): string
    {
        $version = $this->validVersionOrCurrent($start);

        for ($attempt = 0; $attempt < 86400; $attempt++) {
            if (!$this->migrationVersionExists($version)) {
                return $version;
            }

            $date = \DateTimeImmutable::createFromFormat('!YmdHis', $version);
            if ($date === false) {
                $version = date('YmdHis');
                continue;
            }
            $version = $date->modify('+1 second')->format('YmdHis');
        }

        throw new \RuntimeException('Unable to allocate a unique migration version after 86400 seconds');
    }

    private function isValidVersion(string $version): bool
    {
        return preg_match(self::VERSION_PATTERN, $version) === 1;
    }

    /**
     * @return string A real YmdHis value: $start only when it round-trips as a date.
     */
    private function validVersionOrCurrent(?string $start): string
    {
        if ($start !== null && $this->isValidVersion($start)) {
            $date = \DateTimeImmutable::createFromFormat('!YmdHis', $start);
            if ($date !== false && $date->format('YmdHis') === $start) {
                return $start;
            }
        }

        return date('YmdHis');
    }

    /**
     * Serialize generate -> migrate -> verify -> unlink sequences across requests (#1193).
     *
     * Phinx managers are not safe against one shared log table in parallel processes,
     * and the version check-then-write has a race without an exclusive lock. The lock
     * is released automatically when the returned closure is called or the process ends.
     *
     * @return callable():void
     */
    public function acquireMigrationLock(): callable
    {
        $lockPath = $this->migrationsPath . '.migration.lock';
        $handle = @fopen($lockPath, 'c');
        if ($handle === false) {
            throw new \RuntimeException("Cannot open migration lock: {$lockPath}");
        }

        if (!flock($handle, LOCK_EX)) {
            fclose($handle);
            throw new \RuntimeException("Cannot acquire migration lock: {$lockPath}");
        }

        return static function () use ($handle): void {
            flock($handle, LOCK_UN);
            fclose($handle);
        };
    }

    /**
     * Move a failed/retained migration out of Phinx's non-recursive *.php scan.
     *
     * A retained .php with a deterministic class name makes every later migrate()
     * fail (duplicate migration/class; pending failed version blocks the queue).
     * The .retained suffix preserves the bytes for manual recovery while hiding
     * the file from Phinx (#1193). Returns the retained absolute path.
     */
    public function quarantineMigrationFile(string $filePath): string
    {
        if (!is_file($filePath)) {
            return $filePath;
        }

        $target = $filePath . '.retained';
        $suffix = 1;
        while (file_exists($target)) {
            $target = $filePath . '.' . $suffix . '.retained';
            $suffix++;
        }

        if (!@rename($filePath, $target)) {
            // Last resort: keep the bytes but make the file invisible to *.php scan.
            $fallback = $filePath . '.retained';
            if (@file_put_contents($fallback, (string) file_get_contents($filePath)) !== false) {
                @unlink($filePath);
                return $fallback;
            }

            throw new \RuntimeException("Cannot quarantine migration file: {$filePath}");
        }

        return $target;
    }

    /**
     * Whether a version is already occupied by a file or an applied migration.
     */
    private function migrationVersionExists(string $version): bool
    {
        return $this->migrationFileExists($version) || $this->appliedVersionExists($version);
    }

    private function migrationFileExists(string $version): bool
    {
        $matches = glob($this->migrationsPath . $version . '_*.php');

        return $matches !== false && $matches !== [];
    }

    /**
     * Phinx metadata table name; must stay identical to $migrationTable in phinx.php.
     */
    private function migrationLogTable(): string
    {
        $prefix = (string) $this->modx->getOption('table_prefix', null, '');

        return str_replace('`', '', $prefix . 'ms3_migrations');
    }

    /**
     * Check the Phinx log because generated files are removed after apply (#1193).
     * Fail open (return false) when the log/table is unavailable: a missing log
     * must not block field creation, while file collisions are still detected.
     */
    protected function appliedVersionExists(string $version): bool
    {
        if (!$this->isValidVersion($version)) {
            return false;
        }

        try {
            $table = $this->migrationLogTable();
            $stmt = $this->modx->query(
                "SELECT version FROM `{$table}` WHERE version = '{$version}' LIMIT 1"
            );

            if ($stmt === false) {
                return false;
            }

            return (bool) $stmt->fetchColumn();
        } catch (\Throwable) {
            return false;
        }
    }

    private function writeMigrationFile(string $filePath, string $template): void
    {
        $written = @file_put_contents($filePath, $template);
        if ($written === false) {
            throw new \RuntimeException("Failed to write migration file: {$filePath}");
        }
    }

    /**
     * Migration template for adding column
     */
    private function renderAddColumnTemplate(string $className, msExtraField $field): string
    {
        $tableName = $this->resolveTableName($field->get('class'));
        $columnName = $field->get('key');
        $dbtype = $this->mapDbTypeToPhinx($field->get('dbtype'));
        $precision = $this->parsePrecision($field);
        $nullable = $field->get('null') ? 'true' : 'false';
        $default = $this->getDefaultValue($field);
        $attributes = $this->parseAttributes($field);
        $comment = addslashes($field->get('label') ?: $field->get('key'));

        // Generate index code
        $indexCode = '';
        if ($field->hasIndex()) {
            $indexName = $field->getIndexName();
            $indexType = $field->getIndexType();

            if ($indexType === 'UNIQUE') {
                $indexCode = "\n        ->addIndex(['{$columnName}'], ['unique' => true, 'name' => '{$indexName}'])";
            } elseif ($indexType === 'FULLTEXT') {
                $indexCode = "\n        ->addIndex(['{$columnName}'], ['type' => 'fulltext', 'name' => '{$indexName}'])";
            } else { // INDEX
                $indexCode = "\n        ->addIndex(['{$columnName}'], ['name' => '{$indexName}'])";
            }
        }

        return <<<PHP
<?php
declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Auto-generated migration for adding '{$columnName}' to '{$tableName}'
 * Generated: {date('Y-m-d H:i:s')}
 * Extra Field ID: {$field->get('id')}
 */
final class {$className} extends AbstractMigration
{
    public function change(): void
    {
        \$table = \$this->table('{$tableName}');

        \$table->addColumn('{$columnName}', '{$dbtype}', [
            {$precision}
            'null' => {$nullable},
            {$default}
            {$attributes}
            'comment' => '{$comment}',
        ]){$indexCode}
        ->update();
    }
}
PHP;
    }

    /**
     * Migration template for dropping column
     */
    private function renderDropColumnTemplate(string $className, msExtraField $field): string
    {
        $tableName = $this->resolveTableName($field->get('class'));
        $columnName = $field->get('key');
        $indexName = $field->hasIndex() ? $field->getIndexName() : '';

        // If index exists, remove it before dropping column
        $removeIndexCode = '';
        if ($indexName) {
            $removeIndexCode = "\$table->removeIndexByName('{$indexName}');\n        ";
        }

        return <<<PHP
<?php
declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Auto-generated migration for dropping '{$columnName}' from '{$tableName}'
 * Generated: {date('Y-m-d H:i:s')}
 * Extra Field ID: {$field->get('id')}
 */
final class {$className} extends AbstractMigration
{
    public function change(): void
    {
        \$table = \$this->table('{$tableName}');
        {$removeIndexCode}\$table->removeColumn('{$columnName}')
              ->update();
    }
}
PHP;
    }

    /**
     * Generate migration class name
     */
    private function generateClassName(string $action, msExtraField $field): string
    {
        $fieldName = $this->toCamelCase($field->get('key'));
        $tableName = $this->getTableShortName($field->get('class'));

        return "{$action}{$fieldName}To{$tableName}";
    }

    /**
     * Map database types from xPDO to Phinx
     */
    private function mapDbTypeToPhinx(string $dbtype): string
    {
        $map = [
            'tinyint' => 'integer',
            'smallint' => 'integer',
            'mediumint' => 'integer',
            'int' => 'integer',
            'bigint' => 'biginteger',
            'float' => 'float',
            'double' => 'float',
            'decimal' => 'decimal',
            'varchar' => 'string',
            'char' => 'char',
            'text' => 'text',
            'mediumtext' => 'text',
            'longtext' => 'text',
            'tinytext' => 'text',
            'datetime' => 'datetime',
            'timestamp' => 'timestamp',
            'date' => 'date',
            'time' => 'time',
            'year' => 'integer',
            'enum' => 'enum',
            'set' => 'set',
            'json' => 'json',
            'blob' => 'blob',
        ];

        return $map[strtolower($dbtype)] ?? 'string';
    }

    /**
     * Parse precision (length/scale)
     */
    private function parsePrecision(msExtraField $field): string
    {
        $precision = $field->get('precision');
        $dbtype = strtolower($field->get('dbtype'));

        if (empty($precision)) {
            return '';
        }

        // For decimal: precision = "12,2" → limit: 12, scale: 2
        if (in_array($dbtype, ['decimal', 'float', 'double']) && str_contains($precision, ',')) {
            [$limit, $scale] = explode(',', $precision);
            return "'limit' => " . trim($limit) . ", 'scale' => " . trim($scale) . ",\n            ";
        }

        // For varchar, char: precision = "255" → limit: 255
        if (in_array($dbtype, ['varchar', 'char', 'int', 'tinyint', 'smallint'])) {
            return "'limit' => " . intval($precision) . ",\n            ";
        }

        return '';
    }

    /**
     * Get default value
     */
    private function getDefaultValue(msExtraField $field): string
    {
        $defaultType = $field->get('default');

        switch ($defaultType) {
            case 'NULL':
                return "'default' => null,\n            ";
            case 'CURRENT_TIMESTAMP':
                return "'default' => 'CURRENT_TIMESTAMP',\n            ";
            case 'USER_DEFINED':
                $value = $field->get('default_value');
                if (is_numeric($value)) {
                    return "'default' => {$value},\n            ";
                }
                return "'default' => '" . addslashes($value) . "',\n            ";
            default:
                return '';
        }
    }

    /**
     * Parse attributes (unsigned, auto_increment)
     */
    private function parseAttributes(msExtraField $field): string
    {
        $attributes = $field->get('attributes');

        if (empty($attributes)) {
            return '';
        }

        $result = [];

        if (str_contains(strtolower($attributes), 'unsigned')) {
            $result[] = "'signed' => false";
        }

        if (str_contains(strtolower($attributes), 'auto_increment')) {
            $result[] = "'identity' => true";
        }

        return !empty($result) ? implode(', ', $result) . ",\n            " : '';
    }

    /**
     * Whether the model class has its own DB table (not STI / modResource inheritance).
     */
    public function canHostExtraField(string $class): bool
    {
        return $this->ownTableName($class) !== null;
    }

    /**
     * Unprefixed, unquoted table name for Phinx (table_prefix is applied in phinx.php).
     */
    public function resolveTableName(string $class): string
    {
        $table = $this->ownTableName($class);
        if ($table === null) {
            throw new \InvalidArgumentException("Model class cannot host extra fields: {$class}");
        }

        return $table;
    }

    /**
     * Own logical table from mysql metaMap, or null when the class inherits another table.
     */
    private function ownTableName(string $class): ?string
    {
        $mysqlClass = str_replace('\\Model\\', '\\Model\\mysql\\', $class);
        if (!str_starts_with($mysqlClass, 'MiniShop3\\Model\\mysql\\') || !class_exists($mysqlClass)) {
            return null;
        }

        $table = $mysqlClass::$metaMap['table'] ?? null;
        if (!is_string($table) || $table === '') {
            return null;
        }

        $table = trim($table, '`');
        if (str_contains($table, '.')) {
            $parts = explode('.', $table);
            $table = (string) end($parts);
        }

        if ($table === '' || str_contains($table, '`')) {
            return null;
        }

        return $table;
    }

    /**
     * Get short table name for migration class
     */
    private function getTableShortName(string $class): string
    {
        $table = $this->resolveTableName($class);
        $base = preg_replace('/^ms3_/', '', $table) ?? $table;

        return $this->toCamelCase($base);
    }

    private function toCamelCase(string $str): string
    {
        return str_replace('_', '', ucwords($str, '_'));
    }

    private function toSnakeCase(string $str): string
    {
        return strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $str));
    }
}
