<?php

/**
 * Платёжные секреты: нет fallback на site_id, properties не уходят в шаблон
 * (GHSA-wpcm-76x8-p7cc, GHSA-xrq7-g6mr-6mhr).
 *
 * Запуск: php tests/PaymentSecretsExposureTest.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

// 1. getOrderHash не должен считать HMAC на публичном site_id.
$payment = (string) file_get_contents($root . '/src/Controllers/Payment/Payment.php');
if (str_contains($payment, "getOption('site_id')")) {
    $fail('getOrderHash не должен использовать site_id как секрет');
}
if (!str_contains($payment, "throw new \\RuntimeException('ms3_payment_secret is not configured')")) {
    $fail('пустой ms3_payment_secret должен приводить к отказу, а не к хэшу');
}

// 2. Секрет хранится как password-поле.
$settings = (string) file_get_contents($root . '/../../../_build/elements/settings.php');
if (!preg_match("/'ms3_payment_secret'\\s*=>\\s*\\[[^\\]]*'xtype'\\s*=>\\s*'text-password'/s", $settings)) {
    $fail('ms3_payment_secret должен иметь xtype text-password');
}

// 3. Публичный шаблон заказа не получает properties способов оплаты/доставки.
$orderSnippet = (string) file_get_contents($root . '/elements/snippets/ms3_order.php');
if (!str_contains($orderSnippet, "\$deliverySecretKeys = ['properties', 'class', 'validation_rules'];")) {
    $fail('ms3_order должен исключать properties/class/validation_rules доставки');
}
if (!str_contains($orderSnippet, "\$paymentSecretKeys = ['properties', 'class'];")) {
    $fail('ms3_order должен исключать properties/class оплаты');
}

$getOrderSnippet = (string) file_get_contents($root . '/elements/snippets/ms3_get_order.php');
if (!str_contains($getOrderSnippet, 'DeliveryPublicFields::fromEntityOrEmpty')) {
    $fail('ms3_get_order должен отдавать доставку через DeliveryPublicFields');
}
if (!str_contains($getOrderSnippet, 'PaymentPublicFields::fromEntityOrEmpty')) {
    $fail('ms3_get_order должен отдавать оплату через PaymentPublicFields');
}

fwrite(STDOUT, "OK PaymentSecretsExposureTest\n");
