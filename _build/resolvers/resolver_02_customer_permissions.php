<?php

declare(strict_types=1);

use MODX\Revolution\modAccessPolicy;
use MODX\Revolution\modCacheManager;
use MODX\Revolution\modSystemSetting;
use MODX\Revolution\modX;
use xPDO\Transport\xPDOTransport;

/**
 * Customer permissions split from order permissions (#895).
 *
 * Existing policies that already grant msorder_* keep exactly the same
 * access: the matching mscustomer_* permission is added once, without
 * overwriting a value an administrator set explicitly. New installs receive
 * all four permissions via manager_access_policy.php.
 *
 * A provenance setting records which keys this resolver added, so uninstall
 * removes only its own changes and never explicit administrator values.
 *
 * @var xPDOTransport $transport
 * @var array<string, mixed> $options
 */
if (!($transport instanceof xPDOTransport) || !$transport->xpdo) {
    return false;
}

$modx = $transport->xpdo;
$action = $options[xPDOTransport::PACKAGE_ACTION] ?? null;

/** Legacy permission => new customer permission. */
$map = [
    'msorder_list' => 'mscustomer_list',
    'msorder_view' => 'mscustomer_view',
    'msorder_save' => 'mscustomer_save',
    'msorder_remove' => 'mscustomer_remove',
];
$trackingKey = 'ms3_customer_permissions_granted';

/** @return array<int|string, array<string, bool>> */
$loadTracking = static function (modX $modx) use ($trackingKey): array {
    $setting = $modx->getObject(modSystemSetting::class, ['key' => $trackingKey]);
    if (!$setting) {
        return [];
    }
    $decoded = json_decode((string) $setting->get('value'), true);

    return is_array($decoded) ? $decoded : [];
};

/** @param array<int|string, array<string, bool>> $granted */
$saveTracking = static function (modX $modx, array $granted) use ($trackingKey): void {
    $setting = $modx->getObject(modSystemSetting::class, ['key' => $trackingKey]);
    if ($granted === []) {
        if ($setting && !$setting->remove()) {
            $modx->log(modX::LOG_LEVEL_ERROR, '[MiniShop3] Failed to clear customer permission provenance');
        }

        return;
    }
    if (!$setting) {
        $setting = $modx->newObject(modSystemSetting::class);
        $setting->fromArray([
            'key' => $trackingKey,
            'namespace' => 'minishop3',
            'area' => 'ms3_security',
            'xtype' => 'textfield',
        ], '', true, true);
    }
    $setting->set('value', json_encode($granted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    if (!$setting->save()) {
        $modx->log(modX::LOG_LEVEL_ERROR, '[MiniShop3] Failed to store customer permission provenance');

        return;
    }
    if ($setting instanceof modSystemSetting && method_exists($modx, 'setOption')) {
        $modx->setOption($trackingKey, $setting->get('value'));
    }
};

$tracked = $loadTracking($modx);
$changed = [];

foreach ($modx->getIterator(modAccessPolicy::class) as $policy) {
    /** @var modAccessPolicy $policy */
    $data = $policy->get('data');
    if (is_string($data)) {
        $data = json_decode($data, true);
    }
    if (!is_array($data)) {
        continue;
    }

    $original = $data;
    $policyId = (string) $policy->get('id');
    $pending = [];
    if ($action === xPDOTransport::ACTION_UNINSTALL) {
        // Remove only keys this resolver added that still hold the value it
        // wrote; an administrator's later edit must survive uninstall.
        foreach ($tracked[$policyId] ?? [] as $permission => $value) {
            if (!array_key_exists($permission, $data)) {
                // Already gone (e.g. by an admin): nothing to clean up.
                unset($tracked[$policyId][$permission]);
                continue;
            }
            if ($data[$permission] === $value) {
                unset($data[$permission]);
                $pending[$permission] = $value;
                continue;
            }
            // The admin changed the value: it is no longer our grant, so stop
            // tracking it to avoid stripping it on a later uninstall cycle.
            unset($tracked[$policyId][$permission]);
        }
    } else {
        foreach ($map as $legacy => $permission) {
            // Only grant where the old permission was explicitly allowed and
            // the new one is absent; never rewrite an explicit admin choice.
            if (!empty($data[$legacy]) && !array_key_exists($permission, $data)) {
                $data[$permission] = true;
                $pending[$permission] = true;
            }
        }
    }

    if ($data === $original) {
        continue;
    }

    $policy->set('data', $data);
    if (!$policy->save()) {
        $modx->log(
            modX::LOG_LEVEL_ERROR,
            '[MiniShop3] Failed to sync customer permissions for policy ' . (string) $policy->get('name')
        );
        continue;
    }

    // Record provenance only after the policy change actually persisted.
    foreach ($pending as $permission => $value) {
        if ($action === xPDOTransport::ACTION_UNINSTALL) {
            unset($tracked[$policyId][$permission]);
        } else {
            $tracked[$policyId][$permission] = $value;
        }
    }
    $changed[] = (string) $policy->get('name');
}

if ($action === xPDOTransport::ACTION_UNINSTALL) {
    // Drop stale entries even when no policy row needed an update.
    $saveTracking($modx, $tracked);
}

if ($changed === []) {
    return true;
}

if ($action !== xPDOTransport::ACTION_UNINSTALL) {
    $saveTracking($modx, $tracked);
}

$cacheManager = $modx->cacheManager;
if ($cacheManager instanceof modCacheManager) {
    // Policy data lives in the session ACL; refresh it for logged-in users.
    $cacheManager->flushPermissions();
}

$modx->log(
    modX::LOG_LEVEL_INFO,
    '[MiniShop3] Customer permissions synced in policies: ' . implode(', ', $changed)
);

return true;
