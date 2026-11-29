<?php

/**
 * #895: customers, addresses and groups must be guarded by mscustomer_*
 * permissions, with a compatibility resolver for existing policies.
 *
 * Run: php tests/CustomerPermissionSplitTest.php
 */

declare(strict_types=1);

$root = dirname(__DIR__, 4);
$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};
$read = static function (string $path) use ($fail): string {
    $source = @file_get_contents($path);
    if ($source === false) {
        $fail("cannot read {$path}");
    }

    return $source;
};

$customerPermissions = ['mscustomer_list', 'mscustomer_view', 'mscustomer_save', 'mscustomer_remove'];

/** @var array<string, array<string, mixed>> $definitions */
$definitions = require $root . '/core/components/minishop3/config/manager_access_policy.php';
foreach ($customerPermissions as $permission) {
    if (!isset($definitions['miniShopManagerPolicy']['data'][$permission])) {
        $fail("miniShopManagerPolicy must grant {$permission}");
    }
}

foreach (['ru', 'en'] as $lang) {
    $lexicon = $read($root . "/core/components/minishop3/lexicon/{$lang}/permissions.inc.php");
    foreach ($customerPermissions as $permission) {
        if (!str_contains($lexicon, "\$_lang['{$permission}']")) {
            $fail("{$lang} lexicon missing {$permission}");
        }
    }
}

$routes = $read($root . '/core/components/minishop3/config/routes/manager.php');
foreach ([
    ['// Customers: dedicated mscustomer_* permissions (#895)', '// Category products'],
    ['// Customer groups (#669)', '// Option groups'],
] as [$startMarker, $endMarker]) {
    $from = strpos($routes, $startMarker);
    $to = $from === false ? false : strpos($routes, $endMarker, $from);
    if ($from === false || $to === false) {
        $fail("cannot locate route block {$startMarker}");
    }
    $block = substr($routes, $from, $to - $from);
    if (str_contains($block, 'msorder_')) {
        $fail("customer route block still uses msorder_* permission: {$startMarker}");
    }
    foreach ($customerPermissions as $permission) {
        if (!str_contains($block, "'{$permission}'")) {
            $fail("customer route block missing {$permission}");
        }
    }
}

// PII lookups in the order card and field combos must accept the new rights (#613/#921).
if (!preg_match("/'mscustomer_list',\s*'mscustomer_view',\s*'mscustomer_save'/", $routes)) {
    $fail('customer autocomplete and model-field combos must accept mscustomer_* permissions');
}

$resolverPath = $root . '/_build/resolvers/resolver_02_customer_permissions.php';
$resolver = $read($resolverPath);
foreach ($customerPermissions as $permission) {
    if (!str_contains($resolver, "'{$permission}'")) {
        $fail("resolver missing {$permission}");
    }
}
foreach ([
    'array_key_exists($permission, $data)',
    'ACTION_UNINSTALL',
    'flushPermissions()',
    '$policy->save()',
] as $needle) {
    if (!str_contains($resolver, $needle)) {
        $fail("resolver must keep {$needle}");
    }
}

fwrite(STDOUT, "OK CustomerPermissionSplitTest (#895)\n");
exit(0);
