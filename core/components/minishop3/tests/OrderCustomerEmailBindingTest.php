<?php

/**
 * Гостевой заказ не привязывается к аккаунту с неподтверждённым email
 * (GHSA-2fw9-2wwj-j8gc).
 *
 * Иначе тот, кто первым зарегистрировал чужой адрес, получал заказ жертвы
 * вместе с ФИО, телефоном, адресом и составом корзины.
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

if (substr_count($source, 'findVerifiedByEmail') < 3) {
    $fail('findVerifiedByEmail должен быть объявлен и использован в обоих путях привязки');
}

if (!str_contains($source, "get('email_verified_at')")) {
    $fail('привязка должна проверять email_verified_at');
}

if (preg_match('/\$msCustomer\s*=\s*\$this->findByEmail\(/', $source)) {
    $fail('нельзя привязывать заказ через сырой findByEmail без проверки подтверждения');
}

fwrite(STDOUT, "OK OrderCustomerEmailBindingTest\n");
