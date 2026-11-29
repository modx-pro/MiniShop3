<?php

/**
 * #1104: XML schema must stay in sync with generated model metaMaps.
 *
 * A narrow varchar for provider FQCNs silently truncates addon classes on
 * the next parseSchema() rebuild, even though the runtime map allows 255.
 *
 * Run: php tests/SchemaMetaMapConsistencyTest.php
 */

declare(strict_types=1);

require __DIR__ . '/support/xpdo_stub.php';
require __DIR__ . '/support/xpdo_om_stub.php';
require __DIR__ . '/../vendor/autoload.php';

use MiniShop3\Model\mysql\msDelivery;
use MiniShop3\Model\mysql\msPayment;

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

$schemaFile = __DIR__ . '/../schema/minishop3.mysql.schema.xml';
$xml = simplexml_load_file($schemaFile);
if ($xml === false) {
    $fail("cannot parse {$schemaFile}");
}

/**
 * Known historical drift, pinned to the exact current values. TODO: align
 * these two columns in a separate schema-cleanup issue and remove this list
 * (related: #872 for another XML/metaMap mismatch).
 */
$knownDrift = [
    'msPayment.position' => [
        'dbtype' => ['tinyint', 'int'],
        'precision' => ['1', '10'],
    ],
    'msPayment.active' => [
        'dbtype' => ['int', 'tinyint'],
        'precision' => ['10', '1'],
    ],
];

$checked = 0;
foreach (['msDelivery' => msDelivery::$metaMap, 'msPayment' => msPayment::$metaMap] as $name => $map) {
    $object = null;
    foreach ($xml->object as $candidate) {
        if ((string) $candidate['class'] === $name) {
            $object = $candidate;
            break;
        }
    }
    if ($object === null) {
        $fail("schema object {$name} not found");
    }

    foreach ($object->field as $field) {
        $key = (string) $field['key'];
        $meta = $map['fieldMeta'][$key] ?? null;
        if (!is_array($meta)) {
            $fail("{$name}.{$key} missing from generated metaMap");
        }

        $pairs = [
            'dbtype' => [(string) $field['dbtype'], (string) ($meta['dbtype'] ?? '')],
            'precision' => [(string) $field['precision'], (string) ($meta['precision'] ?? '')],
            'phptype' => [(string) $field['phptype'], (string) ($meta['phptype'] ?? '')],
            'null' => [
                (string) $field['null'] === 'true' ? 'true' : 'false',
                !empty($meta['null']) ? 'true' : 'false',
            ],
            'attributes' => [
                trim((string) $field['attributes']),
                trim((string) ($meta['attributes'] ?? '')),
            ],
            'default' => [
                (string) $field['default'],
                (string) ($meta['default'] ?? ''),
            ],
        ];

        foreach ($pairs as $attribute => [$inXml, $inMap]) {
            $allowed = $knownDrift[$name . '.' . $key][$attribute] ?? null;
            if ($allowed !== null) {
                if ($allowed !== [$inXml, $inMap]) {
                    $fail("{$name}.{$key} {$attribute} drift changed: schema={$inXml}, metaMap={$inMap}");
                }
                continue;
            }
            if ($inXml !== $inMap) {
                $fail("{$name}.{$key} {$attribute}: schema={$inXml}, metaMap={$inMap}");
            }
        }
        $checked++;
    }

    foreach (array_keys($map['fieldMeta']) as $mapField) {
        $found = false;
        foreach ($object->field as $field) {
            if ((string) $field['key'] === $mapField) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            $fail("{$name}.{$mapField} exists in metaMap but missing from schema");
        }
    }
}

// The reported case: full provider FQCNs must fit after parseSchema().
foreach (['msDelivery', 'msPayment'] as $name) {
    $classField = null;
    foreach ($xml->object as $object) {
        if ((string) $object['class'] !== $name) {
            continue;
        }
        foreach ($object->field as $field) {
            if ((string) $field['key'] === 'class') {
                $classField = $field;
            }
        }
    }
    if ($classField === null) {
        $fail("{$name}.class missing from XML (#1104)");
    }
    $sampleFqcn = 'Ibochkarev\\Msp3DeliverySkeleton\\Delivery\\SkeletonDelivery';
    if ((int) $classField['precision'] < strlen($sampleFqcn)) {
        $fail('class precision must fit a long provider FQCN (#1104)');
    }
}

fwrite(STDOUT, "OK SchemaMetaMapConsistencyTest (#1104, {$checked} fields)\n");
exit(0);
