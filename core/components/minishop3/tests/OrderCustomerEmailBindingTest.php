<?php

/**
 * Гостевой заказ не привязывается к чужому аккаунту по email
 * (GHSA-2fw9-2wwj-j8gc).
 *
 * Адрес из формы оформления не подтверждён: привязка по нему отдавала заказ
 * и персональные данные тому, кто первым зарегистрировал адрес, а также
 * позволяла «накидать» заказы в чужую историю.
 *
 * Запуск: php tests/OrderCustomerEmailBindingTest.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

$source = (string) file_get_contents($root . '/src/Services/Customer/CustomerOrderResolver.php');
if ($source === '') {
    $fail('не читается CustomerOrderResolver.php');
}

if (preg_match('/\$msCustomer\s*=\s*\$this->findByEmail\(/', $source)) {
    $fail('заказ нельзя привязывать к аккаунту по email');
}

if (!str_contains($source, 'if ($this->findByEmail($email) !== null) {')) {
    $fail('существующий аккаунт с таким email должен оставлять заказ гостевым');
}

if (!str_contains($source, 'left guest: email already belongs to an account')) {
    $fail('отказ привязать заказ к чужому аккаунту должен логироваться');
}

if (str_contains($source, 'findVerifiedByEmail')) {
    $fail('мёртвый findVerifiedByEmail должен быть удалён');
}

fwrite(STDOUT, "OK OrderCustomerEmailBindingTest\n");
