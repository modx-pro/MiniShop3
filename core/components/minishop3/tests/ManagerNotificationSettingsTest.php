<?php

/**
 * Smoke guard: manager notification contact settings are registered for build/lexicons.
 *
 * Regression: #1112 (ms3_phone_manager was read by OrderStatusService but missing from settings/lexicons).
 *
 * Run: php tests/ManagerNotificationSettingsTest.php
 */

declare(strict_types=1);

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

$root = dirname(__DIR__, 4);

$settings = require $root . '/_build/elements/settings.php';
if (!is_array($settings)) {
    $fail('_build/elements/settings.php must return array');
}

foreach (['ms3_email_manager', 'ms3_phone_manager', 'ms3_telegram_manager'] as $key) {
    if (!isset($settings[$key]) || !is_array($settings[$key])) {
        $fail("missing settings entry: {$key}");
    }
    if (($settings[$key]['xtype'] ?? null) !== 'textfield') {
        $fail("{$key}: xtype must be textfield");
    }
    if (($settings[$key]['value'] ?? null) !== '') {
        $fail("{$key}: default value must be empty string");
    }
}

if (($settings['ms3_phone_manager']['area'] ?? null) !== 'ms3_notifications') {
    $fail('ms3_phone_manager must be in ms3_notifications area');
}
if (($settings['ms3_telegram_manager']['area'] ?? null) !== 'ms3_notifications') {
    $fail('ms3_telegram_manager must be in ms3_notifications area');
}

foreach (['ru', 'en'] as $lang) {
    $file = $root . "/core/components/minishop3/lexicon/{$lang}/setting.inc.php";
    $_lang = [];
    require $file;
    foreach (['setting_ms3_phone_manager', 'setting_ms3_phone_manager_desc'] as $key) {
        if (!isset($_lang[$key]) || trim((string) $_lang[$key]) === '') {
            $fail("{$lang} lexicon missing {$key}");
        }
    }
}

fwrite(STDOUT, "OK ManagerNotificationSettingsTest\n");
exit(0);
