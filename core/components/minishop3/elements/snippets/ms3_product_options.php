<?php

use MiniShop3\MiniShop3;
use MiniShop3\Model\msProduct;
use MiniShop3\Model\msProductData;
use MiniShop3\Services\Catalog\CatalogResourceGroupVisibility;
use MiniShop3\Utils\ValuePresence;
use ModxPro\PdoTools\CoreTools;

/** @var \MODX\Revolution\modX $modx */
/** @var array $scriptProperties */
/** @var MiniShop3 $ms3 */

if (!$modx->services->has('ms3')) {
    $modx->log(\MODX\Revolution\modX::LOG_LEVEL_ERROR, '[MiniShop3] Service not registered');
    return '';
}

$ms3 = $modx->services->get('ms3');

$tpl = $modx->getOption('tpl', $scriptProperties, 'tpl.msProductOptions');
if (!empty($input) && empty($product)) {
    $product = $input;
}

$passedProductId = empty($product) ? 0 : \MiniShop3\Utils\SnippetProductResolver::resolveId($product);
$_ms3LoadedById = $passedProductId > 0 && $passedProductId !== (int) $modx->resource->id;
$product = $_ms3LoadedById
    ? $modx->getObject(msProduct::class, ['id' => $passedProductId])
    : $modx->resource;
if (!($product instanceof msProduct)) {
    return $modx->lexicon('ms3_err_options_is_not_msproduct', [
        'id' => $product->id
    ]);
}
if ($_ms3LoadedById && !(new CatalogResourceGroupVisibility($modx))->isVisibleForRequest((int) $product->id)) {
    return '';
}

$ignoreGroups = array_diff(array_map('trim', explode(',', $modx->getOption('ignoreGroups', $scriptProperties, ''))), ['']);
$ignoreOptions = array_diff(array_map('trim', explode(',', $modx->getOption('ignoreOptions', $scriptProperties, ''))), ['']);
$sortGroups = array_diff(array_map('trim', explode(',', $modx->getOption('sortGroups', $scriptProperties, ''))), ['']);
$sortOptions = array_diff(array_map('trim', explode(',', $modx->getOption('sortOptions', $scriptProperties, ''))), ['']);
$onlyOptions = array_diff(array_map('trim', explode(',', $modx->getOption('onlyOptions', $scriptProperties, ''))), ['']);
if (empty($sortOptions) && !empty($onlyOptions)) {
    $sortOptions = $onlyOptions;
}
$groups = !empty($groups)
    ? array_map('trim', explode(',', $groups))
    : [];
/** @var msProductData $data */
if ($data = $product->getOne('Data')) {
    $optionKeys = $data->getOptionKeys();
}
if (empty($optionKeys)) {
    return '';
}
$productData = $product->loadOptions();

$options = [];
foreach ($optionKeys as $key) {
    // Filter by key
    if (!empty($onlyOptions) && $onlyOptions[0] != '' && !in_array($key, $onlyOptions)) {
        continue;
    } elseif (in_array($key, $ignoreOptions)) {
        continue;
    }
    $option = [];
    foreach ($productData as $dataKey => $dataValue) {
        $dataKey = explode('.', $dataKey);
        if ($dataKey[0] == $key && (count($dataKey) > 1)) {
            $option[$dataKey[1]] = $dataValue;
        }
    }

    $skip = (!empty($ignoreGroups) && in_array($option['group_name'] ?? null, $ignoreGroups, true))
        || (!empty($groups) && !in_array($option['group_name'] ?? null, $groups, true));

    if (!$skip) {
        $option['value'] = $product->get($key);
        // Only null/blank strings hide an option; 0 and "0" are valid values (#859).
        if (!ValuePresence::isBlank($option['value'] ?? null)) {
            $options[$key] = $option;
        }
    }
}

if (!empty($sortGroups) && !empty($options)) {
    $sortGroups = array_map('mb_strtolower', $sortGroups);
    uasort($options, function ($a, $b) use ($sortGroups) {
        $ai = array_search(mb_strtolower((string)($a['group_name'] ?? ''), 'utf-8'), $sortGroups, true);
        $bi = array_search(mb_strtolower((string)($b['group_name'] ?? ''), 'utf-8'), $sortGroups, true);
        if ($ai === false && $bi === false) {
            return 0;
        } elseif ($ai === false) {
            return 1;
        } elseif ($bi === false) {
            return -1;
        } elseif ($ai < $bi) {
            return -1;
        } elseif ($ai > $bi) {
            return 1;
        }
        return 0;
    });
}

if (!empty($sortOptions) && !empty($options)) {
    $sortOptions = array_map('mb_strtolower', $sortOptions);
    uksort($options, function ($a, $b) use ($sortOptions) {
        $ai = array_search(mb_strtolower($a, 'utf-8'), $sortOptions, true);
        $bi = array_search(mb_strtolower($b, 'utf-8'), $sortOptions, true);
        if ($ai === false && $bi === false) {
            return 0;
        } elseif ($ai === false) {
            return 1;
        } elseif ($bi === false) {
            return -1;
        } elseif ($ai < $bi) {
            return -1;
        } elseif ($ai > $bi) {
            return 1;
        }
        return 0;
    });
}

$sortOptionValues = $scriptProperties['sortOptionValues'] ?? '';
if (!empty($sortOptionValues)) {
    // Options::sortOptionValues() uses array_multisort() on ['value']; a bare
    // scalar 0/false would throw a TypeError. Sort a normalized copy and map
    // scalar values back so the data contract keeps its original shape (#859).
    $sortable = $options;
    $scalars = [];
    foreach ($sortable as $key => $option) {
        if (in_array('value', array_keys($option), true) && !is_array($option['value'])) {
            $scalars[$key] = true;
            $sortable[$key]['value'] = [$option['value']];
        }
    }
    $sorted = $ms3->options->sortOptionValues($sortable, $sortOptionValues);
    foreach ($sorted as $key => $option) {
        if (isset($scalars[$key])) {
            $options[$key]['value'] = $option['value'][0] ?? $options[$key]['value'];
        } else {
            $options[$key] = $option;
        }
    }
}

$return = $scriptProperties['return'] ?? '';
if (in_array($return, ['data', 'array'], true)) {
    return $options;
}

/** @var CoreTools $pdoTools */
$pdoTools = $modx->services->get(CoreTools::class);

return $pdoTools->getChunk($tpl, [
    'options' => $options,
]);
