<?php

/**
 * Фронтенд-ассеты MiniShop3 не подключаются на страницах без MiniShop3
 * в режиме auto (#1184).
 *
 * Запуск: php tests/FrontendAssetsPolicyTest.php
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use MiniShop3\Services\Frontend\FrontendAssetsPolicy;

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

$assertSame = static function ($expected, $actual, string $case) use ($fail): void {
    if ($actual !== $expected) {
        $fail($case . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};

// --- normalizeMode ---------------------------------------------------------

$assertSame(FrontendAssetsPolicy::MODE_ALWAYS, FrontendAssetsPolicy::normalizeMode('always'), 'always');
$assertSame(FrontendAssetsPolicy::MODE_ALWAYS, FrontendAssetsPolicy::normalizeMode('ALWAYS'), 'ALWAYS');
$assertSame(FrontendAssetsPolicy::MODE_AUTO, FrontendAssetsPolicy::normalizeMode(' auto '), 'auto');
$assertSame(FrontendAssetsPolicy::MODE_NEVER, FrontendAssetsPolicy::normalizeMode('Never'), 'never');
$assertSame(FrontendAssetsPolicy::MODE_ALWAYS, FrontendAssetsPolicy::normalizeMode(''), 'пустая строка');
$assertSame(FrontendAssetsPolicy::MODE_ALWAYS, FrontendAssetsPolicy::normalizeMode('unknown'), 'неизвестное значение');
$assertSame(FrontendAssetsPolicy::MODE_ALWAYS, FrontendAssetsPolicy::normalizeMode(null), 'null');
$assertSame(FrontendAssetsPolicy::MODE_ALWAYS, FrontendAssetsPolicy::normalizeMode(['auto']), 'массив');

// --- shouldRegister --------------------------------------------------------

$assertSame(true, FrontendAssetsPolicy::shouldRegister('always', ''), 'always подключает даже пустую страницу');
$assertSame(false, FrontendAssetsPolicy::shouldRegister('never', '[[!msCart]]'), 'never не подключает');
$assertSame(false, FrontendAssetsPolicy::shouldRegister('auto', ''), 'auto: пустая страница');
$assertSame(false, FrontendAssetsPolicy::shouldRegister('auto', '<p>Обычная статья</p>'), 'auto: без MiniShop3');
$assertSame(true, FrontendAssetsPolicy::shouldRegister('auto', '[[!msCart? &tpl=`x`]]'), 'auto: сниппет msCart');
$assertSame(true, FrontendAssetsPolicy::shouldRegister('auto', '<script>ms3Config = {};</script>'), 'auto: ms3Config');
$assertSame(true, FrontendAssetsPolicy::shouldRegister('auto', '<form class="ms3-order"></form>'), 'auto: ms3-разметка');
$assertSame(true, FrontendAssetsPolicy::shouldRegister('auto', '[[$page]]', '[[!msOrder]]'), 'auto: шаблон со сниппетом');
$assertSame(false, FrontendAssetsPolicy::shouldRegister('auto', '[[$blog]]', '<p>Блог</p>'), 'auto: шаблон без MiniShop3');

// --- pageUsesMiniShop3 -----------------------------------------------------

$assertSame(true, FrontendAssetsPolicy::pageUsesMiniShop3('[[!msProducts]]'), 'сниппет msProducts');
$assertSame(true, FrontendAssetsPolicy::pageUsesMiniShop3('[[msOrderTotal]]'), 'сниппет msOrderTotal');
$assertSame(true, FrontendAssetsPolicy::pageUsesMiniShop3('[[! msCart]]'), 'сниппет с пробелом');
$assertSame(true, FrontendAssetsPolicy::pageUsesMiniShop3('[[$ms3_cart]]'), 'чанк ms3');
$assertSame(true, FrontendAssetsPolicy::pageUsesMiniShop3('MS3_CART'), 'регистр не важен');
$assertSame(true, FrontendAssetsPolicy::pageUsesMiniShop3('ms3-product-options'), 'дефис');
$assertSame(false, FrontendAssetsPolicy::pageUsesMiniShop3('[[!mshop]]'), 'чужой сниппет');
$assertSame(false, FrontendAssetsPolicy::pageUsesMiniShop3('<p>Блог</p>'), 'без MiniShop3');

fwrite(STDOUT, "OK FrontendAssetsPolicyTest\n");
