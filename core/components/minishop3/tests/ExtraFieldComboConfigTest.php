<?php

/**
 * Regression #1194: extra field combo-select supports model source config.
 *
 * Run: php tests/ExtraFieldComboConfigTest.php
 */

declare(strict_types=1);

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

$root = dirname(__DIR__);
$read = static function (string $rel) use ($root, $fail): string {
    $path = $root . '/' . $rel;
    $s = @file_get_contents($path);
    if ($s === false) {
        $fail("cannot read {$rel}");
    }
    return $s;
};

$migration = $read('migrations/20270103120000_add_combo_config_to_extra_fields.php');
foreach (['combo_config', 'ms3_extra_fields', 'select_options'] as $needle) {
    if (!str_contains($migration, $needle)) {
        $fail("migration missing {$needle}");
    }
}

$schema = $read('schema/minishop3.mysql.schema.xml');
if (!str_contains($schema, 'field key="combo_config"')) {
    $fail('schema missing combo_config');
}

$model = $read('src/Model/mysql/msExtraField.php');
if (!str_contains($model, "'combo_config'")) {
    $fail('mysql model map missing combo_config');
}

$service = $read('src/Services/ExtraFieldsService.php');
foreach (['normalizeComboSelectData', 'resolveExtraFieldComboOptions', 'buildComboSelectConfig', 'extra_field_id', "combo_config"] as $needle) {
    if (!str_contains($service, $needle)) {
        $fail("service missing {$needle}");
    }
}

$routes = $read('config/routes/manager.php');
if (!str_contains($routes, "/{id}/combo-options") || !str_contains($routes, 'getComboOptions')) {
    $fail('routes missing combo-options endpoint');
}

$controller = $read('src/Controllers/Api/Manager/ExtraFieldsController.php');
if (!str_contains($controller, 'getComboOptions') || !str_contains($controller, 'resolveExtraFieldComboOptions')) {
    $fail('controller missing combo-options action');
}

$orderSection = $read('../../../vueManager/src/components/order/OrderExtraFieldsSection.vue');
foreach (['select_options', 'combo_config', 'fieldId'] as $needle) {
    if (!str_contains($orderSection, $needle)) {
        $fail("OrderExtraFieldsSection missing {$needle}");
    }
}

$dynamic = $read('../../../vueManager/src/components/DynamicField.vue');
foreach (['combo_config', 'resolved_options', '/api/mgr/extra-fields/', 'extra_field_id'] as $needle) {
    if (!str_contains($dynamic, $needle)) {
        $fail("DynamicField missing {$needle}");
    }
}

$manager = $read('../../../vueManager/src/components/ExtraFieldsManager.vue');
foreach (['combo_source_type', 'combo_class', 'buildComboConfigFromForm', 'combo_config'] as $needle) {
    if (!str_contains($manager, $needle)) {
        $fail("ExtraFieldsManager missing {$needle}");
    }
}

fwrite(STDOUT, "OK ExtraFieldComboConfigTest\n");
exit(0);
