<?php

/**
 * Behavioural test for the #895 compatibility resolver.
 *
 * Standalone (no MODX/MySQL). Run: php tests/CustomerPermissionResolverTest.php
 */

declare(strict_types=1);

namespace xPDO\Transport {
    if (!class_exists(xPDOTransport::class, false)) {
        class xPDOTransport
        {
            public const ACTION_INSTALL = 1;
            public const ACTION_UPGRADE = 2;
            public const ACTION_UNINSTALL = 3;
            public const PACKAGE_ACTION = 'package_action';

            public $xpdo;
        }
    }
}

namespace MODX\Revolution {
    if (!class_exists(modAccessPolicy::class, false)) {
        class modAccessPolicy
        {
            public array $fields = [];
            public bool $saved = false;

            public function __construct(array $fields = [])
            {
                $this->fields = $fields;
            }

            public function get($key)
            {
                return $this->fields[$key] ?? null;
            }

            public function set($key, $value): void
            {
                $this->fields[$key] = $value;
            }

            public function save(): bool
            {
                $this->saved = true;

                return true;
            }
        }
    }

    if (!class_exists(modSystemSetting::class, false)) {
        class modSystemSetting
        {
            public array $fields = [];

            public function __construct(array $fields = [])
            {
                $this->fields = $fields;
            }

            public function fromArray(array $fields, $prefix = '', $nativeKey = false, $setPrimaryKeys = false): void
            {
                $this->fields = array_merge($this->fields, $fields);
            }

            public function get($key)
            {
                return $this->fields[$key] ?? null;
            }

            public function set($key, $value): void
            {
                $this->fields[$key] = $value;
            }

            public function save(): bool
            {
                return true;
            }

            public function remove(): bool
            {
                return true;
            }
        }
    }

    if (!class_exists(modCacheManager::class, false)) {
        class modCacheManager
        {
            public int $flushes = 0;

            public function flushPermissions(): void
            {
                $this->flushes++;
            }
        }
    }
}

namespace {
    require __DIR__ . '/stubs/ModxStub.php';

    use MODX\Revolution\modAccessPolicy;
    use MODX\Revolution\modCacheManager;
    use MODX\Revolution\modSystemSetting;
    use MODX\Revolution\modX;
    use xPDO\Transport\xPDOTransport;

    $fail = static function (string $message): never {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    };

    $resolver = dirname(__DIR__, 4) . '/_build/resolvers/resolver_02_customer_permissions.php';

    $makeModx = static function (array $policies): array {
        $modx = new class ($policies) extends modX {
            /** @param list<modAccessPolicy> $policies */
            public $cacheManager;
            public ?modSystemSetting $setting = null;

            /** @param list<modAccessPolicy> $policies */
            public function __construct(private array $policies)
            {
                parent::__construct();
                $this->cacheManager = new modCacheManager();
            }

            public function getIterator($className, $criteria = null, $cacheFlag = true): \ArrayIterator
            {
                return new \ArrayIterator($this->policies);
            }

            public function getObject($className, $criteria = null, $cacheFlag = true)
            {
                return $className === modSystemSetting::class ? $this->setting : null;
            }

            public function newObject($className, $fields = null, $cacheFlag = true)
            {
                if ($className === modSystemSetting::class) {
                    $this->setting = new modSystemSetting();

                    return $this->setting;
                }

                return null;
            }

            public function setOption($key, $value): void
            {
            }
        };

        return [$modx, $modx->cacheManager];
    };

    $run = static function (modX $modx, int $action) use ($resolver): void {
        $transport = new xPDOTransport();
        $transport->xpdo = $modx;
        $options = [xPDOTransport::PACKAGE_ACTION => $action];
        require $resolver;
    };

    $full = new modAccessPolicy([
        'id' => 1,
        'name' => 'Administrator',
        'data' => ['msorder_list' => true, 'msorder_save' => true, 'msorder_view' => true, 'msorder_remove' => true],
    ]);
    $explicitOff = new modAccessPolicy([
        'id' => 2,
        'name' => 'Custom',
        'data' => ['msorder_list' => true, 'mscustomer_list' => false],
    ]);
    $unrelated = new modAccessPolicy([
        'id' => 3,
        'name' => 'Unrelated',
        'data' => ['view' => true],
    ]);
    [$modx, $cache] = $makeModx([$full, $explicitOff, $unrelated]);

    $run($modx, xPDOTransport::ACTION_UPGRADE);

    foreach (['mscustomer_list', 'mscustomer_view', 'mscustomer_save', 'mscustomer_remove'] as $permission) {
        if (($full->get('data')[$permission] ?? null) !== true) {
            $fail("Administrator must receive {$permission}");
        }
    }
    if (($explicitOff->get('data')['mscustomer_list'] ?? null) !== false) {
        $fail('explicitly disabled mscustomer_list must not be overwritten');
    }
    if (array_key_exists('mscustomer_save', $explicitOff->get('data'))) {
        $fail('permission must not be granted without its legacy msorder_* counterpart');
    }
    if ($unrelated->saved) {
        $fail('policy without msorder_* permissions must stay untouched');
    }
    if ($cache->flushes !== 1) {
        $fail('permissions cache must be flushed after policy change');
    }

    $tracking = json_decode((string) $modx->setting?->get('value'), true);
    if (!is_array($tracking) || !isset($tracking[(string) $full->get('id')]['mscustomer_save'])) {
        $fail('resolver must record which permissions it granted');
    }
    if (isset($tracking[(string) $explicitOff->get('id')]['mscustomer_list'])) {
        $fail('explicitly disabled permission must not be recorded as granted');
    }

    // Second run must be a no-op.
    $full->saved = false;
    $explicitOff->saved = false;
    $run($modx, xPDOTransport::ACTION_UPGRADE);
    if ($full->saved || $explicitOff->saved || $cache->flushes !== 1) {
        $fail('resolver must be idempotent');
    }

    // Uninstall removes the added permissions from foreign policies.
    [$modx2] = $makeModx([$full, $explicitOff]);
    $modx2->setting = $modx->setting;
    $run($modx2, xPDOTransport::ACTION_UNINSTALL);
    foreach (['mscustomer_list', 'mscustomer_view', 'mscustomer_save', 'mscustomer_remove'] as $permission) {
        if (array_key_exists($permission, $full->get('data'))) {
            $fail("uninstall must remove {$permission}");
        }
    }

    if (($explicitOff->get('data')['mscustomer_list'] ?? null) !== false) {
        $fail('uninstall must not remove an explicit administrator value');
    }

    // Grant -> admin edit -> uninstall: an edited value is not our grant and
    // must stay, with its provenance dropped.
    $edited = new modAccessPolicy([
        'id' => 4,
        'name' => 'Edited',
        'data' => ['msorder_save' => true],
    ]);
    [$modx3] = $makeModx([$edited]);
    $run($modx3, xPDOTransport::ACTION_UPGRADE);
    $edited->set('data', array_merge($edited->get('data'), ['mscustomer_save' => false]));
    $run($modx3, xPDOTransport::ACTION_UNINSTALL);
    if (($edited->get('data')['mscustomer_save'] ?? null) !== false) {
        $fail('admin-edited permission must survive uninstall');
    }
    $trackingAfter = json_decode((string) $modx3->setting?->get('value'), true);
    if (is_array($trackingAfter) && isset($trackingAfter['4']['mscustomer_save'])) {
        $fail('provenance for an admin-edited permission must be dropped');
    }

    fwrite(STDOUT, "OK CustomerPermissionResolverTest (#895)\n");
    exit(0);
}
