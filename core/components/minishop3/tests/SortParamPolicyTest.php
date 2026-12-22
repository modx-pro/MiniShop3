<?php

/**
 * Параметры сортировки из запроса не попадают в ORDER BY как есть:
 * колонка берётся только из известного списка, направление — ASC/DESC
 * (GHSA-pwmr-rhfm-qxxv, GHSA-83w6-h68p-wc2v).
 *
 * Ключ импорта (GHSA-c85q-6f34-3g4f) валидируется отдельно в
 * ImportCsvRunValidator по полям модели.
 *
 * Запуск: php tests/SortParamPolicyTest.php
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use MiniShop3\Services\Grid\SortParamPolicy;

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

$assertSame = static function ($expected, $actual, string $case) use ($fail): void {
    if ($actual !== $expected) {
        $fail($case . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};

$columns = ['id', 'pagetitle', 'menuindex'];

// --- pickColumn ------------------------------------------------------------

$assertSame('pagetitle', SortParamPolicy::pickColumn('pagetitle', $columns, 'id'), 'известная колонка');
$assertSame('id', SortParamPolicy::pickColumn('', $columns, 'id'), 'пустая колонка -> default');
$assertSame('id', SortParamPolicy::pickColumn(null, $columns, 'id'), 'null -> default');
$assertSame('id', SortParamPolicy::pickColumn('password', $columns, 'id'), 'неизвестная колонка -> default');
$assertSame(
    'id',
    SortParamPolicy::pickColumn('id, IF((SELECT COUNT(*) FROM modx_users) > 0, id, pagetitle)', $columns, 'id'),
    'SQL-выражение -> default'
);
$assertSame(
    'id',
    SortParamPolicy::pickColumn('id, EXTRACTVALUE(1,CONCAT(0x7e,(SELECT version())))', $columns, 'id'),
    'error-based выражение -> default'
);
$assertSame('menuindex', SortParamPolicy::pickColumn('menuindex', $columns, 'id'), 'вторая известная колонка');
$assertSame('id', SortParamPolicy::pickColumn(['id'], $columns, 'id'), 'массив вместо строки -> default');
$assertSame('id', SortParamPolicy::pickColumn(123, $columns, 'id'), 'число вместо строки -> default');

// --- direction -------------------------------------------------------------

$assertSame('DESC', SortParamPolicy::direction('DESC'), 'DESC');
$assertSame('DESC', SortParamPolicy::direction('desc'), 'desc в нижнем регистре');
$assertSame('ASC', SortParamPolicy::direction('ASC'), 'ASC');
$assertSame('ASC', SortParamPolicy::direction(''), 'пустое -> ASC');
$assertSame('ASC', SortParamPolicy::direction(null), 'null -> ASC');
$assertSame('ASC', SortParamPolicy::direction('DESC; DROP TABLE x'), 'мусор -> ASC');
$assertSame('ASC', SortParamPolicy::direction(['DESC']), 'массив -> ASC');

fwrite(STDOUT, "OK SortParamPolicyTest\n");
