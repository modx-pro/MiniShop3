<?php

/**
 * Смена email в кабинете: текущий пароль обязателен, старые токены
 * подтверждения отзываются (GHSA-rf36-mmr7-f774).
 *
 * Запуск: php tests/ProfileEmailChangeSecurityTest.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

$controller = (string) file_get_contents($root . '/src/Controllers/Api/Web/CustomerProfileController.php');
if ($controller === '') {
    $fail('не читается CustomerProfileController.php');
}

// Оба пути (полный и быстрый апдейт) должны требовать пароль.
if (substr_count($controller, 'checkEmailChangePassword(') < 3) {
    $fail('update() и updateField() должны вызывать checkEmailChangePassword');
}
if (!str_contains($controller, 'PasswordAuthProvider::verifyPassword')) {
    $fail('проверка пароля должна идти через PasswordAuthProvider::verifyPassword');
}
if (!str_contains($controller, 'TYPE_EMAIL_VERIFICATION')) {
    $fail('при смене email должны отзываться токены email_verification');
}

$tpl = (string) file_get_contents($root . '/elements/chunks/ms3_customer_profile.tpl');
if (!str_contains($tpl, 'name="password"')) {
    $fail('в форме профиля нет поля текущего пароля');
}

foreach (['ru', 'en'] as $lang) {
    $lexicon = (string) file_get_contents($root . "/lexicon/{$lang}/customer.inc.php");
    foreach (['ms3_customer_err_password_invalid', 'ms3_customer_current_password'] as $key) {
        if (!str_contains($lexicon, $key)) {
            $fail("в лексиконе {$lang} нет ключа {$key}");
        }
    }
}

fwrite(STDOUT, "OK ProfileEmailChangeSecurityTest\n");
