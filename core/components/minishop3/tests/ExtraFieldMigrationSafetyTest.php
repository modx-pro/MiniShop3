<?php

/**
 * Regression #1193: same-second extra-field migrations must not collide on Phinx
 * versions, a "successful" migration without the column must not silently corrupt
 * the schema map, and failed migration files must be quarantined (not left in the
 * *.php scan) while remaining recoverable.
 *
 * Run: php tests/ExtraFieldMigrationSafetyTest.php
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/support/xpdo_stub.php';
require_once __DIR__ . '/support/xpdo_om_stub.php';
require_once __DIR__ . '/stubs/ModxStub.php';

use MiniShop3\Model\msExtraField;
use MiniShop3\Services\ExtraFieldsService;
use MiniShop3\Services\MigrationGenerator;
use MODX\Revolution\modX;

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

$assertTrue = static function (bool $value, string $label) use ($fail): void {
    if (!$value) {
        $fail($label);
    }
};

$tempDir = sys_get_temp_dir() . '/ms3_1193_' . bin2hex(random_bytes(4));
if (!mkdir($tempDir, 0777, true) && !is_dir($tempDir)) {
    $fail('cannot create temp migrations dir');
}

register_shutdown_function(static function () use ($tempDir): void {
    foreach ((array) glob($tempDir . '/*') as $file) {
        @unlink($file);
    }
    @rmdir($tempDir);
});

$modx = new modX();

// --- Version allocation: file collision + applied Phinx log collision --------

$generator = new class ($modx) extends MigrationGenerator {
    /** @var array<string, bool> */
    public array $appliedVersions = [];

    protected function appliedVersionExists(string $version): bool
    {
        return isset($this->appliedVersions[$version]);
    }
};

$pathProperty = new ReflectionProperty(MigrationGenerator::class, 'migrationsPath');
$pathProperty->setValue($generator, rtrim($tempDir, '/') . '/');

$assertSame(
    '20270102120000',
    $generator->uniqueVersion('20270102120000'),
    'free version is returned as-is'
);
$assertTrue(
    preg_match('/^\d{14}$/', $generator->uniqueVersion()) === 1,
    'default version stays 14 digits (Phinx validateVersion)'
);

file_put_contents($tempDir . '/20270102120000_add_color_to_products.php', '<?php');
$generator->appliedVersions['20270102120001'] = true;

$assertSame(
    '20270102120002',
    $generator->uniqueVersion('20270102120000'),
    'version advances past both an occupied file and an applied log entry'
);

// Impossible calendar date falls back to the current clock instead of rolling over.
$fallback = $generator->uniqueVersion('20270230120000');
$assertTrue(
    preg_match('/^\d{14}$/', $fallback) === 1 && $fallback !== '20270230120000',
    'invalid date start is rejected and replaced'
);

// file_put_contents() failure must be surfaced, not ignored.
$write = new ReflectionMethod(MigrationGenerator::class, 'writeMigrationFile');
try {
    $write->invoke($generator, $tempDir . '/missing-dir/migration.php', '<?php');
    $fail('writeMigrationFile must throw when the file cannot be written');
} catch (\RuntimeException $e) {
    $assertTrue(str_contains($e->getMessage(), 'Failed to write migration file'), 'write error message');
}

// --- Quarantine + lock -------------------------------------------------------

$activeMigration = $tempDir . '/20270102120500_add_size_to_products.php';
file_put_contents($activeMigration, '<?php // migration');
$retained = $generator->quarantineMigrationFile($activeMigration);
$assertTrue(!is_file($activeMigration), 'original .php moved out of Phinx scan');
$assertTrue(is_file($retained), 'quarantined bytes retained');
$assertSame([], glob($tempDir . '/20270102120500_*.php') ?: [], 'no active *.php left for that version');
$assertTrue(
    str_ends_with($retained, '.retained'),
    'quarantined file uses .retained suffix (non-recursive *.php glob ignores it)'
);

$release = $generator->acquireMigrationLock();
$assertTrue(is_file($tempDir . '/.migration.lock'), 'lock file created');
$release();

// --- Real Phinx-log SQL path (prefix/table/version) ---------------------------

$queryModx = new class extends modX {
    /** @var list<string> */
    public array $queries = [];
    public mixed $stmt = null;
    public bool $throw = false;

    public function getOption($key, $options = null, $default = null)
    {
        return $key === 'table_prefix' ? 'modx_' : parent::getOption($key, $options, $default);
    }

    public function query($sql, ...$params): mixed
    {
        $this->queries[] = (string) $sql;
        if ($this->throw) {
            throw new \RuntimeException('db down');
        }

        return $this->stmt;
    }
};

$sqlGenerator = new MigrationGenerator($queryModx);
$logTableMethod = new ReflectionMethod(MigrationGenerator::class, 'appliedVersionExists');

$statement = new class {
    public function fetchColumn(): string
    {
        return '20270102120000';
    }
};
$queryModx->stmt = $statement;
$assertTrue(
    $logTableMethod->invoke($sqlGenerator, '20270102120000') === true,
    'applied version detected from log row'
);
$lastQuery = end($queryModx->queries);
$assertTrue(
    is_string($lastQuery)
    && str_contains($lastQuery, '`modx_ms3_migrations`')
    && str_contains($lastQuery, "'20270102120000'"),
    'log query uses prefixed ms3_migrations table and the validated version'
);

$queryModx->stmt = false;
$assertTrue($logTableMethod->invoke($sqlGenerator, '20270102120000') === false, 'false statement fails open');
$queryModx->throw = true;
$assertTrue($logTableMethod->invoke($sqlGenerator, '20270102120000') === false, 'query exception fails open');
$assertTrue($logTableMethod->invoke($sqlGenerator, 'not-a-version') === false, 'bad version rejected');

// --- Service outcome handling ------------------------------------------------

$field = new class extends msExtraField {
    public int $removeCalls = 0;

    public function get($key)
    {
        return match ($key) {
            'class' => 'MiniShop3\\Model\\msProductData',
            'key' => 'warranty_months',
            default => null,
        };
    }

    public function remove(?array $ancestors = []): bool
    {
        $this->removeCalls++;

        return true;
    }
};

$service = new class extends ExtraFieldsService {
    public ?bool $columnState = true;

    public function __construct()
    {
    }

    protected function columnStateForField(msExtraField $field): ?bool
    {
        return $this->columnState;
    }
};

$modxProperty = new ReflectionProperty(ExtraFieldsService::class, 'modx');
$modxProperty->setValue($service, $modx);
$generatorProperty = new ReflectionProperty(ExtraFieldsService::class, 'migrationGenerator');
$generatorProperty->setValue($service, $generator);

$addOutcome = new ReflectionMethod(ExtraFieldsService::class, 'handleAddMigrationOutcome');
$dropOutcome = new ReflectionMethod(ExtraFieldsService::class, 'handleDropMigrationOutcome');

$newMigrationFile = static function (string $name) use ($tempDir): string {
    $path = $tempDir . '/' . $name;
    file_put_contents($path, '<?php // generated');

    return $path;
};

// 1) Migration itself failed + column confidently absent: rollback + quarantine.
$file = $newMigrationFile('20270102120600_add_warranty_months_to_products.php');
$field->removeCalls = 0;
$service->columnState = false;
$result = $addOutcome->invoke($service, $field, ['success' => false, 'message' => 'phinx boom'], $file);
$assertTrue($result['success'] === false, 'failed migration returns error');
$assertSame(1, $field->removeCalls, 'confident absence rolls field row back');
$assertTrue(!is_file($file), 'failed add migration quarantined out of *.php scan');
$assertTrue(is_file((string) $result['retained_file']), 'retained path points at preserved bytes');

// 2) Phinx success but column missing (version collision): rollback + quarantine.
$file = $newMigrationFile('20270102120700_add_warranty_months_to_products.php');
$field->removeCalls = 0;
$service->columnState = false;
$result = $addOutcome->invoke($service, $field, ['success' => true, 'output' => 'All Done'], $file);
$assertTrue($result['success'] === false, 'missing column after success is an error');
$assertTrue(str_contains((string) $result['message'], 'warranty_months'), 'message names column');
$assertSame(1, $field->removeCalls, 'collision rolls field row back');
$assertTrue(!is_file($file), 'collision file quarantined');

// 3) Schema state unknown: metadata preserved, file quarantined, no rollback.
$file = $newMigrationFile('20270102120800_add_warranty_months_to_products.php');
$field->removeCalls = 0;
$service->columnState = null;
$result = $addOutcome->invoke($service, $field, ['success' => true, 'output' => ''], $file);
$assertTrue($result['success'] === false, 'unknown state is an error, not silent success');
$assertSame(0, $field->removeCalls, 'unknown schema state must not delete field metadata');
$assertTrue(!is_file($file), 'unknown-state file quarantined');

// 4) Column exists: verification passes and the caller still owns unlink.
$file = $newMigrationFile('20270102120900_add_warranty_months_to_products.php');
$field->removeCalls = 0;
$service->columnState = true;
$result = $addOutcome->invoke($service, $field, ['success' => true, 'output' => ''], $file);
$assertSame(null, $result, 'existing column passes verification');
$assertSame(0, $field->removeCalls, 'no rollback when column exists');
$assertTrue(is_file($file), 'handler does not delete the successful migration file');

// 5) Migration failed but column exists (partial DDL): keep metadata.
$file = $newMigrationFile('20270102121000_add_warranty_months_to_products.php');
$field->removeCalls = 0;
$service->columnState = true;
$result = $addOutcome->invoke($service, $field, ['success' => false, 'message' => 'index duplicate'], $file);
$assertTrue($result['success'] === false, 'partial DDL failure reported');
$assertSame(0, $field->removeCalls, 'existing column keeps field metadata despite migration error');
$assertTrue(!is_file($file), 'partial-DDL file quarantined');

// --- DROP outcomes -----------------------------------------------------------

// 6) Drop failed: metadata kept, file quarantined.
$file = $newMigrationFile('20270102121100_drop_warranty_months_from_products.php');
$service->columnState = true;
$result = $dropOutcome->invoke($service, $field, ['success' => false, 'message' => 'boom'], $file);
$assertTrue($result['success'] === false, 'drop failure is an error');
$assertTrue(!is_file($file), 'failed drop file quarantined');
$assertTrue(is_file((string) $result['retained_file']), 'drop bytes preserved');

// 7) Drop success, column gone: caller may unlink and remove metadata.
$file = $newMigrationFile('20270102121200_drop_warranty_months_from_products.php');
$service->columnState = false;
$result = $dropOutcome->invoke($service, $field, ['success' => true], $file);
$assertSame(null, $result, 'gone column allows drop completion');
$assertTrue(is_file($file), 'handler leaves successful drop file for caller unlink');

// 8) Drop success but column still present: error + quarantine, metadata safe.
$file = $newMigrationFile('20270102121300_drop_warranty_months_from_products.php');
$service->columnState = true;
$result = $dropOutcome->invoke($service, $field, ['success' => true], $file);
$assertTrue($result['success'] === false, 'remaining column after drop is an error');
$assertTrue(!is_file($file), 'ineffective drop file quarantined');

// 9) Drop success but check unknown: fail closed, quarantine.
$file = $newMigrationFile('20270102121400_drop_warranty_months_from_products.php');
$service->columnState = null;
$result = $dropOutcome->invoke($service, $field, ['success' => true], $file);
$assertTrue($result['success'] === false, 'unknown drop state fails closed');
$assertTrue(!is_file($file), 'unknown-state drop file quarantined');

fwrite(STDOUT, "OK ExtraFieldMigrationSafetyTest\n");
exit(0);
