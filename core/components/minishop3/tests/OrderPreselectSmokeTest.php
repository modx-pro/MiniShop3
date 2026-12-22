<?php

/**
 * #1185: преселект доставки/оплаты в корзине и фильтрация оплат по доставке.
 *
 * Запуск: php tests/OrderPreselectSmokeTest.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

// Чанк отдаёт матрицу доставка → оплата в data-атрибут.
$chunk = (string) file_get_contents($root . '/elements/chunks/ms3_order.tpl');
if (!str_contains($chunk, 'data-payments="{$delivery.payments | join : \',\'}"')) {
    $fail('ms3_order.tpl: у radio доставки должен быть data-payments из $delivery.payments');
}

$ui = (string) file_get_contents(
    $root . '/../../../assets/components/minishop3/js/web/ui/OrderUI.js'
);

foreach (['preselectDefaults (', 'syncPayments (', 'allowedPaymentIds (', 'saveDraftField ('] as $method) {
    if (!str_contains($ui, $method)) {
        $fail("OrderUI.js: отсутствует метод {$method}");
    }
}

// Преселект вызывается при инициализации формы и при смене доставки.
if (substr_count($ui, 'this.preselectDefaults(form)') < 1) {
    $fail('OrderUI.js: initForm должен вызывать preselectDefaults');
}
if (!preg_match('/input\.name === \'delivery_id\'[\s\S]*?syncPayments\(input\.form\)/', $ui)) {
    $fail('OrderUI.js: смена доставки должна синхронизировать список оплат');
}

// Никакого выбора до подтверждения API: checked ставится после успешного saveDraftField.
if (!preg_match('/saveDraftField\(\'delivery_id\'[\s\S]*?first\.checked = true/', $ui)) {
    $fail('OrderUI.js: выбор доставки должен подтверждаться запросом до checked');
}
if (!preg_match('/saveDraftField\(\'payment_id\'[\s\S]*?first\.checked = true/', $ui)) {
    $fail('OrderUI.js: выбор оплаты должен подтверждаться запросом до checked');
}

fwrite(STDOUT, "OK OrderPreselectSmokeTest\n");
