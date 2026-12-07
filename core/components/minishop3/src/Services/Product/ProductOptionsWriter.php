<?php

declare(strict_types=1);

namespace MiniShop3\Services\Product;

use MiniShop3\Model\msProductData;
use MiniShop3\Model\msProductOption;
use MODX\Revolution\modX;

/**
 * Synchronizes msProductOption rows from JSON fields or explicit option arrays.
 */
class ProductOptionsWriter
{
    use ProductDataExplicitFieldsTrait;

    protected modX $modx;

    public function __construct(modX $modx)
    {
        $this->modx = $modx;
    }

    /**
     * @param list<string> $repeaterKeys Repeater/key-value JSON field keys to exclude from option sync
     */
    public function saveOptions(
        msProductData $productData,
        ?array $options = null,
        bool $removeOther = true,
        array $repeaterKeys = []
    ): void {
        $optionsExplicit = $options !== null;

        if (!$optionsExplicit) {
            $options = $this->collectJsonFieldOptions($productData, $repeaterKeys);
        }

        // When options=null we only sync JSON fields — do not remove custom category options
        $removeOther = $optionsExplicit ? $removeOther : false;

        /** @var msProductOption $optionInstance */
        $optionInstance = $this->modx->newObject(msProductOption::class);
        $optionInstance->saveProductOptions((int) $productData->get('id'), $options, $removeOther);

        // Explicit option save must keep matching JSON columns in sync, otherwise the next
        // plain msProductData::save() re-syncs stale column values back into options (#1117).
        if ($optionsExplicit) {
            $this->syncJsonFieldsFromExplicitOptions($productData, $options, $removeOther, $repeaterKeys);
        }
    }

    /**
     * @param list<string> $repeaterKeys JSON keys excluded from option sync (repeaters, key-value)
     * @return array<string, mixed>
     */
    private function collectJsonFieldOptions(msProductData $productData, array $repeaterKeys): array
    {
        $rawFields = $this->readExplicitFields($productData);
        $repeaterKeySet = array_fill_keys($repeaterKeys, true);
        $options = [];

        foreach ($productData->_fieldMeta as $key => $meta) {
            if (($meta['phptype'] ?? '') !== 'json') {
                continue;
            }
            if (isset($repeaterKeySet[$key]) || !array_key_exists($key, $rawFields)) {
                continue;
            }

            $fieldValue = $productData->get($key);
            // Treat only null and empty string as empty; 0 and "0" are valid values
            $options[$key] = ($fieldValue !== null && $fieldValue !== '') ? $fieldValue : null;
        }

        return $options;
    }

    /**
     * Mirror explicit option values into matching JSON productData columns (#1117).
     *
     * @param array<string, mixed> $options
     * @param list<string> $repeaterKeys
     */
    private function syncJsonFieldsFromExplicitOptions(
        msProductData $productData,
        array $options,
        bool $removeOther,
        array $repeaterKeys
    ): void {
        $repeaterKeySet = array_fill_keys($repeaterKeys, true);
        $changedKeys = [];

        foreach ($productData->_fieldMeta as $key => $meta) {
            if (($meta['phptype'] ?? '') !== 'json') {
                continue;
            }
            if (isset($repeaterKeySet[$key])) {
                continue;
            }

            if (array_key_exists($key, $options)) {
                $normalized = $productData->prepareOptionValues($options[$key]);
                $current = $productData->prepareOptionValues($productData->get($key));
                if ($current !== $normalized) {
                    $productData->set($key, $normalized);
                    $changedKeys[] = $key;
                }
                continue;
            }

            if ($removeOther) {
                $current = $productData->prepareOptionValues($productData->get($key));
                if ($current !== null) {
                    $productData->set($key, null);
                    $changedKeys[] = $key;
                }
            }
        }

        if (!empty($changedKeys)) {
            $this->persistJsonColumns($productData, $changedKeys);
        }
    }

    /**
     * Persist only selected JSON columns without triggering msProductData option sync.
     *
     * @param list<string> $keys
     */
    private function persistJsonColumns(msProductData $productData, array $keys): void
    {
        $id = (int) $productData->get('id');
        if ($id <= 0 || empty($keys)) {
            return;
        }

        $table = $this->modx->getTableName(msProductData::class);
        $sets = [];
        $params = [];

        foreach ($keys as $key) {
            if (!isset($productData->_fieldMeta[$key])) {
                continue;
            }

            $value = $productData->get($key);
            if ($value === null) {
                $encoded = null;
            } elseif (is_array($value)) {
                $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($encoded === false) {
                    $this->modx->log(
                        modX::LOG_LEVEL_ERROR,
                        '[ProductOptionsWriter] Failed to encode JSON column "' . $key . '" for product #' . $id
                    );
                    continue;
                }
            } else {
                $encoded = (string) $value;
            }

            $sets[] = $this->modx->escape($key) . ' = ?';
            $params[] = $encoded;
        }

        if (empty($sets)) {
            return;
        }

        $params[] = $id;
        $stmt = $this->modx->prepare('UPDATE ' . $table . ' SET ' . implode(', ', $sets) . ' WHERE id = ?');
        if ($stmt === false) {
            $this->modx->log(
                modX::LOG_LEVEL_ERROR,
                '[ProductOptionsWriter] Failed to prepare JSON column sync for product #' . $id
            );
            return;
        }

        if ($stmt->execute($params) === false) {
            $this->modx->log(
                modX::LOG_LEVEL_ERROR,
                '[ProductOptionsWriter] Failed to persist JSON column sync for product #' . $id
            );
        }
    }
}
