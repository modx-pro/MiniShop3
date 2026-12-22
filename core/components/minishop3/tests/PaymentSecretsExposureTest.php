<?php

/**
 * Платёжные секреты: нет fallback на site_id, properties не уходят в шаблон
 * (GHSA-wpcm-76x8-p7cc, GHSA-xrq7-g6mr-6mhr).
 *
 * Запуск: php tests/PaymentSecretsExposureTest.php
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use MiniShop3\Services\Delivery\DeliveryPublicFields;
use MiniShop3\Services\Payment\PaymentPublicFields;

$root = dirname(__DIR__);

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

// --- 1. getOrderHash не должен считать HMAC на публичном site_id -----------

$paymentSource = (string) file_get_contents($root . '/src/Controllers/Payment/Payment.php');
if (str_contains($paymentSource, "getOption('site_id')")) {
    $fail('getOrderHash не должен использовать site_id как секрет');
}
if (!str_contains($paymentSource, "throw new \\RuntimeException('ms3_payment_secret is not configured')")) {
    $fail('пустой ms3_payment_secret должен приводить к отказу, а не к хэшу');
}

// --- 2. Секрет хранится как password-поле --------------------------------

$settings = (string) file_get_contents($root . '/../../../_build/elements/settings.php');
if (!preg_match("/'ms3_payment_secret'\\s*=>\\s*\\[[^\\]]*'xtype'\\s*=>\\s*'text-password'/s", $settings)) {
    $fail('ms3_payment_secret должен иметь xtype text-password');
}

// --- 3. Политика публичных полей -----------------------------------------

foreach ([PaymentPublicFields::class, DeliveryPublicFields::class] as $class) {
    if (array_intersect($class::FIELDS, $class::SECRET_FIELDS) !== []) {
        $fail("{$class}: секретное поле не должно входить в публичный allowlist");
    }

    foreach ($class::SECRET_FIELDS as $secret) {
        if (in_array($secret, $class::selectableColumns([$secret]), true)) {
            $fail("{$class}: selectableColumns не должен пропускать {$secret}");
        }
    }

    if ($class::selectableColumns([]) !== ['id']) {
        $fail("{$class}: пустой запрос должен сводиться к id, иначе xPDO выберет все колонки");
    }
}

// --- 4. Сниппеты заказа не отдают секреты ---------------------------------

$orderSnippet = (string) file_get_contents($root . '/elements/snippets/ms3_order.php');
foreach (['DeliveryPublicFields::SECRET_FIELDS', 'PaymentPublicFields::SECRET_FIELDS'] as $needle) {
    if (!str_contains($orderSnippet, $needle)) {
        $fail("ms3_order должен исключать секреты через {$needle}");
    }
}
if (!preg_match('/SECRET_FIELDS,\s*true\s*\)/', $orderSnippet)) {
    $fail('секреты должны исключаться пятым аргументом getSelectColumns (exclude=true)');
}
if (!str_contains($orderSnippet, 'selectableColumns(')) {
    $fail('явный список колонок должен проходить через selectableColumns');
}

$getOrderSnippet = (string) file_get_contents($root . '/elements/snippets/ms3_get_order.php');
if (!str_contains($getOrderSnippet, 'DeliveryPublicFields::fromEntityOrEmpty')) {
    $fail('ms3_get_order должен отдавать доставку через DeliveryPublicFields');
}
if (!str_contains($getOrderSnippet, 'PaymentPublicFields::fromEntityOrEmpty')) {
    $fail('ms3_get_order должен отдавать оплату через PaymentPublicFields');
}

fwrite(STDOUT, "OK PaymentSecretsExposureTest\n");
