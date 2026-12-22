<?php

/**
 * Фронтенд-ассеты MiniShop3 не подключаются на страницах без MiniShop3
 * в режиме auto (GHSA-… #1184).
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

foreach (['always', 'ALWAYS', ' auto ', '', 'unknown', null, ['auto']] as $value) {
    $expected = is_string($value) && strtolower(trim($value)) === 'auto'
        ? FrontendAssetsPolicy::MODE_AUTO
        : FrontendAssetsPolicy::MODE_ALWAYS;

    $assertSame($expected, FrontendAssetsPolicy::normalizeMode($value), 'normalize ' . var_export($value, true));
}
$assertSame(FrontendAssetsPolicy::MODE_NEVER, FrontendAssetsPolicy::normalizeMode('Never'), 'never');

// --- shouldRegister --------------------------------------------------------

$assertSame(true, FrontendAssetsPolicy::shouldRegister('always', ''), 'always подключает даже пустую страницу');
$assertSame(false, FrontendAssetsPolicy::shouldRegister('never', '[[!ms3_cart]]'), 'never не подключает');
$assertSame(false, FrontendAssetsPolicy::shouldRegister('auto', ''), 'auto: пустая страница');
$assertSame(false, FrontendAssetsPolicy::shouldRegister('auto', '<p>Обычная статья</p>'), 'auto: без MiniShop3');
$assertSame(true, FrontendAssetsPolicy::shouldRegister('auto', '[[!ms3_cart? &tpl=`x`]]'), 'auto: сниппет');
$assertSame(true, FrontendAssetsPolicy::shouldRegister('auto', '<script>ms3Config = {};</script>'), 'auto: ms3Config');
$assertSame(true, FrontendAssetsPolicy::shouldRegister('auto', '<form class="ms3-order"></form>'), 'auto: ms3-разметка');
$assertSame(true, FrontendAssetsPolicy::shouldRegister('auto', '[[$no-ms3]]', '[[!ms3_order]]'), 'auto: шаблон');
$assertSame(false, FrontendAssetsPolicy::shouldRegister('auto', '[[$blog]]', '<p>Блог</p>'), 'auto: шаблон без MiniShop3');

// --- pageUsesMiniShop3 -----------------------------------------------------

$assertSame(true, FrontendAssetsPolicy::pageUsesMiniShop3('MS3_CART'), 'регистр не важен');
$assertSame(true, FrontendAssetsPolicy::pageUsesMiniShop3('ms3-product-options'), 'дефис');
$assertSame(false, FrontendAssetsPolicy::pageUsesMiniShop3('mshop3'), 'чужой префикс');

fwrite(STDOUT, "OK FrontendAssetsPolicyTest\n");
