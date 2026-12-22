<?php

/**
 * Импорт CSV не выходит за границу каталога через соседний каталог с общим
 * префиксом (GHSA-492w-7xg7-898g, #924).
 *
 * Запуск: php tests/ImportPathBoundaryTest.php
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use MiniShop3\Services\Product\Import\ImportCsvPathGuard;

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

$assertSame = static function ($expected, $actual, string $case) use ($fail): void {
    if ($actual !== $expected) {
        $fail($case . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ms3_import_boundary_' . getmypid();
$base = $tmp . DIRECTORY_SEPARATOR . 'site';
$sibling = $tmp . DIRECTORY_SEPARATOR . 'site-backup';
@mkdir($base, 0777, true);
@mkdir($sibling, 0777, true);

$inside = $base . DIRECTORY_SEPARATOR . 'ok.csv';
$outside = $sibling . DIRECTORY_SEPARATOR . 'dump.csv';
file_put_contents($inside, "a,b\n");
file_put_contents($outside, "a,b\n");

$cleanup = static function () use ($inside, $outside, $base, $sibling, $tmp): void {
    @unlink($inside);
    @unlink($outside);
    @rmdir($base);
    @rmdir($sibling);
    @rmdir($tmp);
};

$assertSame(realpath($inside), ImportCsvPathGuard::resolveCsvFileUnderBase('ok.csv', $base), 'файл внутри base');
$assertSame(null, ImportCsvPathGuard::resolveCsvFileUnderBase('../site-backup/dump.csv', $base), 'выход через ..');
$assertSame(null, ImportCsvPathGuard::resolveCsvFileUnderBase($outside, $base), 'сосед с общим префиксом');
$assertSame(null, ImportCsvPathGuard::resolveCsvFileUnderBase('missing.csv', $base), 'несуществующий файл');

$image = $base . DIRECTORY_SEPARATOR . 'img.png';
$outsideImage = $sibling . DIRECTORY_SEPARATOR . 'secret.png';
file_put_contents($image, 'x');
file_put_contents($outsideImage, 'x');

$assertSame(realpath($image), ImportCsvPathGuard::resolveAssetUnderBase('img.png', $base), 'ассет внутри base');
$assertSame(null, ImportCsvPathGuard::resolveAssetUnderBase('../site-backup/secret.png', $base), 'ассет из соседа');

// Симлинк внутри base на файл снаружи: проверять должна именно граница,
// а старый str_contains('..') такой путь пропускает.
$link = $base . DIRECTORY_SEPARATOR . 'link.png';
if (@symlink($outsideImage, $link)) {
    $assertSame(null, ImportCsvPathGuard::resolveAssetUnderBase('link.png', $base), 'симлинк за границу');
    @unlink($link);
}

$csvLink = $base . DIRECTORY_SEPARATOR . 'link.csv';
if (@symlink($outside, $csvLink)) {
    $assertSame(null, ImportCsvPathGuard::resolveCsvFileUnderBase('link.csv', $base), 'csv-симлинк за границу');
    @unlink($csvLink);
}

@unlink($image);
@unlink($outsideImage);
$cleanup();

// Preview обязан использовать ту же границу, а не сравнение префиксов.
$preview = (string) file_get_contents(__DIR__ . '/../src/Processors/Utilities/Import/Preview.php');
if (str_contains($preview, 'str_starts_with($realPath, $realBasePath)')) {
    $fail('Preview.php не должен сравнивать пути через str_starts_with');
}
if (!str_contains($preview, 'PathBoundary::resolveInside')) {
    $fail('Preview.php должен использовать PathBoundary::resolveInside');
}
if (!str_contains($preview, 'is_file($fullPath)')) {
    $fail('Preview.php должен проверять is_file до границы');
}

fwrite(STDOUT, "OK ImportPathBoundaryTest\n");
