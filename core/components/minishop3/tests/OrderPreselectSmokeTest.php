<?php

/**
 * #1185: преселект доставки/оплаты в корзине и фильтрация оплат по доставке.
 *
 * Запуск: php tests/OrderPreselectSmokeTest.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$web = $root . '/../../../assets/components/minishop3/js/web';

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

$read = static function (string $path) use ($fail): string {
    $content = file_get_contents($path);
    if ($content === false || $content === '') {
        $fail("не читается {$path}");
    }

    return $content;
};

// Чанк отдаёт матрицу доставка → оплата в data-атрибут.
$chunk = $read($root . '/elements/chunks/ms3_order.tpl');
if (!str_contains($chunk, 'data-payments="{$delivery.payments | join : \',\'}"')) {
    $fail('ms3_order.tpl: у radio доставки должен быть data-payments из $delivery.payments');
}

// Одиночная запись черновика вместо двух add.
$api = $read($web . '/core/OrderAPI.js');
if (!str_contains($api, 'async set (fields)') || !str_contains($api, "'/api/v1/order/set'")) {
    $fail('OrderAPI.js: нужен set(fields) через /api/v1/order/set');
}

$ui = $read($web . '/ui/OrderUI.js');

foreach (['preselectDefaults (', 'syncPaymentVisibility (', 'allowedPaymentIds (', 'firstAllowedPayment (', 'checkedInput (', 'saveDraftFields ('] as $method) {
    if (!str_contains($ui, $method)) {
        $fail("OrderUI.js: отсутствует метод {$method}");
    }
}

// Преселект выполняется при инициализации формы, а смена доставки
// перефильтровывает оплаты.
if (!str_contains($ui, 'this.preselectDefaults(form)')) {
    $fail('OrderUI.js: initForm должен вызывать preselectDefaults');
}
if (!preg_match('/input\.name === \'delivery_id\'[\s\S]*?syncPaymentVisibility\(input\.form, input\)/', $ui)) {
    $fail('OrderUI.js: смена доставки должна синхронизировать список оплат');
}

// Никакого выбора до подтверждения API: checked ставится после записи в черновик.
if (!preg_match('/saveDraftFields\(fields\)[\s\S]*?delivery\.checked = true/', $ui)) {
    $fail('OrderUI.js: выбор доставки должен подтверждаться записью до checked');
}
if (!preg_match('/saveDraftFields\(fields\)[\s\S]*?payment\.checked = true/', $ui)) {
    $fail('OrderUI.js: выбор оплаты должен подтверждаться записью до checked');
}

fwrite(STDOUT, "OK: OrderPreselectSmokeTest\n");
