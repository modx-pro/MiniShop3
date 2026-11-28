<?php

/**
 * Behavioral guard for #930: the upgrade resolver must generate a random
 * payment secret, remember the legacy site_id key and refresh the settings cache.
 *
 * Standalone smoke test: php tests/PaymentSecretResolverTest.php
 */

declare(strict_types=1);

namespace xPDO\Transport {
    class xPDOTransport
    {
        public const ACTION_INSTALL = 1;
        public const ACTION_UPGRADE = 2;
        public const ACTION_UNINSTALL = 3;
        public const PACKAGE_ACTION = 'package_action';

        public $xpdo;
    }
}

namespace MODX\Revolution {
    class modSystemSetting
    {
        /** @var array<string, mixed> */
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
    }

    class modX
    {
        public const LOG_LEVEL_ERROR = 1;
        public const LOG_LEVEL_WARN = 2;
        public const LOG_LEVEL_INFO = 3;

        public array $config = ['table_prefix' => 'modx_'];

        /** @var array<string, modSystemSetting> */
        public array $settings = [];

        /** @var list<modSystemSetting> */
        public array $created = [];

        /** @var array<string, mixed> */
        public array $options = ['site_id' => 'site-id-legacy-key'];

        public object $lexicon;
        public object $cacheManager;

        public function __construct()
        {
            $this->lexicon = new class {
                public function load(string ...$topics): void
                {
                }
            };
            $this->cacheManager = new class {
                public int $refreshes = 0;

                public function refresh(array $targets): void
                {
                    $this->refreshes++;
                }
            };
        }

        public function prepare($sql)
        {
            return new class {
                public function execute(array $params = []): void
                {
                }

                public function fetchColumn()
                {
                    return 1;
                }
            };
        }

        public function getObject($className, $criteria = null, $cacheFlag = true)
        {
            $key = is_array($criteria) ? ($criteria['key'] ?? '') : '';

            return $this->settings[$key] ?? null;
        }

        public function newObject($className, $fields = null, $cacheFlag = true)
        {
            $setting = new modSystemSetting();
            $this->created[] = $setting;

            return $setting;
        }

        public function getOption($key, $options = null, $default = null, $skipEmpty = false)
        {
            return $this->options[$key] ?? $default;
        }

        public function setOption($key, $value): void
        {
            $this->options[$key] = $value;
        }

        public function lexicon($key, array $params = []): string
        {
            return $key;
        }

        public function log($level, $message): void
        {
        }

        public function removeCollection($className, $criteria): void
        {
        }
    }
}

namespace {
    use MODX\Revolution\modSystemSetting;
    use MODX\Revolution\modX;
    use xPDO\Transport\xPDOTransport;

    $fail = static function (string $message): never {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    };

    $resolver = dirname(__DIR__, 4) . '/_build/resolvers/resolver_03_settings.php';
    if (!is_file($resolver)) {
        $fail("Missing {$resolver}");
    }

    $find = static function (modX $modx, string $key) {
        foreach (array_merge(array_values($modx->settings), $modx->created) as $setting) {
            if ($setting->get('key') === $key) {
                return $setting;
            }
        }

        return null;
    };

    $run = static function (modX $modx, int $action) use ($resolver): void {
        $transport = new xPDOTransport();
        $transport->xpdo = $modx;
        $options = [xPDOTransport::PACKAGE_ACTION => $action];
        require $resolver;
    };

    // Upgrade from an empty secret: random key + legacy site_id + cache refresh.
    $modx = new modX();
    $modx->settings['ms3_payment_secret'] = new modSystemSetting(['value' => '']);
    $run($modx, xPDOTransport::ACTION_UPGRADE);

    $secret = (string) $modx->settings['ms3_payment_secret']->get('value');
    if (preg_match('/^[a-f0-9]{64}$/', $secret) !== 1) {
        $fail('Resolver must generate a 64-hex payment secret (#930)');
    }
    if (((($find($modx, 'ms3_payment_secret_legacy'))?->get('value') ?? '')) !== 'site-id-legacy-key') {
        $fail('Upgrade must keep the old site_id key as legacy verification secret (#930)');
    }
    if ($modx->cacheManager->refreshes < 1 || $modx->options['ms3_payment_secret'] !== $secret) {
        $fail('Resolver must refresh settings cache and setOption() after generating the secret (#930)');
    }

    // Fresh install: no legacy key, but a random secret is still generated.
    $fresh = new modX();
    $fresh->settings['ms3_payment_secret'] = new modSystemSetting(['value' => '']);
    $run($fresh, xPDOTransport::ACTION_INSTALL);
    if (preg_match('/^[a-f0-9]{64}$/', (string) $fresh->settings['ms3_payment_secret']->get('value')) !== 1) {
        $fail('Install must also generate a payment secret (#930)');
    }
    if (isset($fresh->settings['ms3_payment_secret_legacy'])) {
        $fail('Fresh install must not create a legacy signing key (#930)');
    }

    // A configured secret is preserved, including on upgrade.
    $configured = new modX();
    $configured->settings['ms3_payment_secret'] = new modSystemSetting(['value' => 'my-secret']);
    $run($configured, xPDOTransport::ACTION_UPGRADE);
    if ($configured->settings['ms3_payment_secret']->get('value') !== 'my-secret') {
        $fail('Configured payment secret must be preserved (#930)');
    }

    // Missing row is created instead of silently skipped.
    $missing = new modX();
    $run($missing, xPDOTransport::ACTION_INSTALL);
    $createdSecret = $find($missing, 'ms3_payment_secret');
    if ($createdSecret === null || preg_match('/^[a-f0-9]{64}$/', (string) $createdSecret->get('value')) !== 1) {
        $fail('Resolver must create the setting when its row is missing (#930)');
    }

    fwrite(STDOUT, "OK PaymentSecretResolverTest (#930)\n");
    exit(0);
}
