<?php

/**
 * Чанки кабинета и checkout не выводят значения в атрибутах и textarea
 * без экранирования (GHSA-vgc8-w22q-257x, GHSA-m7x6-crh6-c6pj).
 *
 * Запуск: php tests/CabinetChunksEscapingTest.php
 */

declare(strict_types=1);

$chunksDir = __DIR__ . '/../elements/chunks/';
$files = [
    'ms3_customer_profile.tpl',
    'ms3_customer_address_form.tpl',
    'ms3_customer_address_row.tpl',
    'ms3_customer_order_details.tpl',
    'ms3_customer_sidebar.tpl',
    'ms3_customer.tpl',
    'ms3_order.tpl',
];

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

foreach ($files as $file) {
    $content = file_get_contents($chunksDir . $file);
    if ($content === false) {
        $fail("не читается {$file}");
    }

    if (preg_match_all('/value="\{\$[^}"]+\}"/', $content, $matches)) {
        foreach ($matches[0] as $match) {
            if (!str_contains($match, '|')) {
                $fail("{$file}: неэкранированный value: {$match}");
            }
        }
    }

    if (preg_match_all('/>\{\$[^}"]+\}<\/textarea>/', $content, $matches)) {
        foreach ($matches[0] as $match) {
            if (!str_contains($match, '|')) {
                $fail("{$file}: неэкранированный textarea: {$match}");
            }
        }
    }
}

// data-address уходит в атрибут в одиночных кавычках: json_encode без
// JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT (15) небезопасен.
$order = (string) file_get_contents($chunksDir . 'ms3_order.tpl');
if (!str_contains($order, "data-address='{\$address | json_encode : 15}'")) {
    $fail('ms3_order.tpl: data-address должен кодироваться с флагами JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT');
}

fwrite(STDOUT, "OK CabinetChunksEscapingTest\n");
