<?php

/**
 * msGetOrder: гость не может смотреть чужой гостевой заказ по числовому id
 * (черновик GHSA-2hmh-qrxg-69pw).
 *
 * Раньше доступ проверялся рыхлым сравнением user_id заказа с id текущего
 * пользователя, а у анонима id = 0 как и у гостевого заказа.
 *
 * Запуск: php tests/OrderViewAccessTest.php
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use MiniShop3\Services\Order\OrderViewAccess;

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

$assert = static function (bool $expected, bool $actual, string $case) use ($fail): void {
    if ($expected !== $actual) {
        $fail($case . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};

// Регрессия: гость (0) против гостевого заказа (0) больше не совпадает.
$assert(false, OrderViewAccess::canView(5, [], 0, 0, 0, 0, false, false), 'гость не видит чужой гостевой заказ');
$assert(false, OrderViewAccess::canView(5, [], 0, 0, 10, 0, false, false), 'гость не видит заказ покупателя');
$assert(false, OrderViewAccess::canView(5, [], 10, 0, 10, 0, false, false), 'гость не видит заказ залогиненного пользователя');

// Свой заказ по-прежнему виден.
$assert(true, OrderViewAccess::canView(5, [], 10, 10, 0, 0, false, false), 'пользователь видит свой заказ');
$assert(true, OrderViewAccess::canView(5, [], 0, 0, 10, 10, false, false), 'покупатель видит свой заказ');

// Заказ, оформленный в этой сессии.
$assert(true, OrderViewAccess::canView(5, [5], 0, 0, 0, 0, false, false), 'заказ из сессии виден');
$assert(false, OrderViewAccess::canView(6, [5], 0, 0, 0, 0, false, false), 'другой заказ не виден');

// Менеджер и UUID-ссылка.
$assert(true, OrderViewAccess::canView(5, [], 0, 1, 0, 0, true, false), 'менеджер видит любой заказ');
$assert(true, OrderViewAccess::canView(5, [], 0, 0, 0, 0, false, true), 'uuid-ссылка работает');

// Wiring: сниппет должен звать проверку доступа, а не держать её копию.
$snippet = (string) file_get_contents(__DIR__ . '/../elements/snippets/ms3_get_order.php');
if (!str_contains($snippet, 'OrderViewAccess::canView')) {
    $fail('ms3_get_order.php должен использовать OrderViewAccess::canView');
}
if (!str_contains($snippet, 'ManagerOrderPresenter::HIDDEN_ORDER_FIELDS')) {
    $fail('ms3_get_order.php не должен отдавать секретные поля заказа в чанк');
}

fwrite(STDOUT, "OK OrderViewAccessTest\n");
