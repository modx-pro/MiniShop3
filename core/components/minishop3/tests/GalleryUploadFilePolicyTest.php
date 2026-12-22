<?php

/**
 * Политика загрузки в галерею: пустой allowedFileTypes больше не разрешает
 * любое расширение, а имя файла не может содержать точку (shell.php.jpg).
 *
 * Запуск: php tests/GalleryUploadFilePolicyTest.php
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use MiniShop3\Services\Gallery\UploadFilePolicy;

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

$assertSame = static function ($expected, $actual, string $case) use ($fail): void {
    if ($actual !== $expected) {
        $fail($case . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};

// --- allowedExtensions -----------------------------------------------------

$assertSame(
    ['jpg', 'png'],
    UploadFilePolicy::allowedExtensions(['allowedFileTypes' => ' JPG, png ']),
    'явный список нормализуется'
);

$assertSame(
    ['jpg', 'png'],
    UploadFilePolicy::allowedExtensions(['allowedFileTypes' => '', 'imageExtensions' => 'jpg,png']),
    'пустой allowedFileTypes откатывается к imageExtensions'
);

$assertSame(
    UploadFilePolicy::DEFAULT_IMAGE_EXTENSIONS,
    UploadFilePolicy::allowedExtensions([]),
    'источник без настроек даёт безопасный дефолт'
);

foreach (['php', 'phtml', 'phar', 'html', 'svg'] as $dangerous) {
    if (in_array($dangerous, UploadFilePolicy::allowedExtensions([]), true)) {
        $fail("опасное расширение {$dangerous} в дефолтном allowlist");
    }
}

$assertSame(
    ['jpg', 'webp'],
    UploadFilePolicy::imageExtensions(['imageExtensions' => 'jpg,webp']),
    'imageExtensions'
);

$assertSame(
    UploadFilePolicy::DEFAULT_IMAGE_EXTENSIONS,
    UploadFilePolicy::imageExtensions([]),
    'пустые imageExtensions дают безопасный набор изображений'
);

$assertSame(
    ['jpg', 'pdf'],
    UploadFilePolicy::allowedExtensions(['allowedFileTypes' => 'php,html,svg,js,jpg,pdf']),
    'исполняемые и разметочные расширения вычитаются даже из настроек source'
);

// --- safeBaseName ----------------------------------------------------------

$assertSame('shell-php', UploadFilePolicy::safeBaseName('shell.php', 'aabbcc'), 'точка не сохраняется');
$assertSame('x-onmouseover-alert-1', UploadFilePolicy::safeBaseName('x" onmouseover="alert(1)', 'h'), 'кавычки и скобки вычищаются');
$assertSame('aabbcc', UploadFilePolicy::safeBaseName('', 'aabbcc'), 'пустое имя откатывается к fallback');
$assertSame('aabbcc', UploadFilePolicy::safeBaseName('...', 'aabbcc'), 'имя из одних точек откатывается к fallback');
$assertSame('file', UploadFilePolicy::safeBaseName('', ''), 'без имени и fallback получается file');
$assertSame('jpeg-1', UploadFilePolicy::safeBaseName('JPEG 1', 'h'), 'регистр приводится, пробел заменяется');

foreach (['shell.php', 'a.b.c', 'x.php.jpg', '....'] as $name) {
    if (str_contains(UploadFilePolicy::safeBaseName($name, 'hash'), '.')) {
        $fail('точка осталась в имени: ' . $name);
    }
}

fwrite(STDOUT, "OK GalleryUploadFilePolicyTest\n");
