<?php

use MiniShop3\MiniShop3;
use MiniShop3\Model\msProduct;
use MiniShop3\Model\msProductData;
use MiniShop3\Model\msProductFile;
use MiniShop3\Model\msProductOption;
use MiniShop3\Model\msVendor;
use MiniShop3\Utils\ProductThumbnailJoin;
use MODX\Revolution\modX;
use ModxPro\PdoTools\Fetch;

/** @var modX $modx */
/** @var array $scriptProperties */
/** @var MiniShop3 $ms3 */

if (isset($_POST['render'])) {
    unset($_POST['render']);
}

if (!$modx->services->has('ms3')) {
    $modx->log(modX::LOG_LEVEL_ERROR, '[MiniShop3] Service not registered');
    return '';
}

$ms3 = $modx->services->get('ms3');
$ms3->initialize($modx->context->key);

// Load lexicons for template
$modx->lexicon->load('minishop3:cart');

/** @var \MiniShop3\Services\TokenService $tokenService */
$tokenService = $modx->services->get('ms3_token_service');
$token = !empty($scriptProperties['customer_token'])
    ? $scriptProperties['customer_token']
    : $tokenService->resolveOrCreateToken();

// hideOnThanks: when set to 1/true, this msCart call returns empty on the
// thanks page (detected by the ?msorder= URL parameter MS3 redirects to
// after a successful order). Default: false — cart renders normally even
// on the thanks page, so mini-cart blocks in the global layout keep showing
// the (typically empty) cart state.
$hideRaw = $modx->getOption('hideOnThanks', $scriptProperties, false);
$hideOnThanks = is_bool($hideRaw)
    ? $hideRaw
    : filter_var($hideRaw, FILTER_VALIDATE_BOOLEAN);
if ($hideOnThanks && !empty($_GET['msorder'])) {
    return '';
}

$ms3->cart->initialize($modx->context->key, $token);

// Cart output order comes from the cart itself, not from the query: rows are re-keyed
// by product id below and rendered by iterating $cart. &sortby/&sortdir were merged
// into the pdoFetch config and silently lost, so they are dropped with a warning
// instead of pretending to work (#800).
$ignoredSortProperties = [];
foreach (['sortby', 'sortdir'] as $ignoredSortProperty) {
    if (isset($scriptProperties[$ignoredSortProperty])) {
        $ignoredSortProperties[] = $ignoredSortProperty;
        unset($scriptProperties[$ignoredSortProperty]);
    }
}
if ($ignoredSortProperties !== []) {
    $modx->log(
        modX::LOG_LEVEL_WARN,
        '[MiniShop3] ms3_cart ignored ' . implode(', ', $ignoredSortProperties)
        . ': product order follows the cart, not the query (#800)'
    );
}

$ms3->registerSnippet($scriptProperties);
/** @var Fetch $pdoFetch */
$pdoFetch = $modx->services->get(Fetch::class);
$pdoFetch->addTime('pdoTools loaded.');

$tpl = $modx->getOption('tpl', $scriptProperties, 'tpl.msCart');
$return = $modx->getOption('return', $scriptProperties, 'tpl');
$toPlaceholder = $modx->getOption('toPlaceholder', $scriptProperties, '');
$showLog = $modx->getOption('showLog', $scriptProperties, false);
$response = $ms3->cart->get();
$cart = $response['data']['cart'];
$status = $response['data']['status'];
$products = [];
$total = ['count' => 0, 'weight' => 0, 'cost' => 0, 'discount' => 0, 'positions' => 0];

/**
 * Overwrite snippet totals with cart status (after msOnGetStatusCart). Keys match CartItemManager::calculateStatus().
 *
 * If a plugin only overrides part of $status (e.g. only total_cost), line-derived total.discount may no longer
 * match total.cost; treat matching keys in $status as canonical for header totals — row-level discount_* on products
 * still reflect per-position math.
 */
$applyStatusToTotal = static function (array &$total, array $status): void {
    $map = [
        'total_cost' => ['cost', 'float'],
        'total_count' => ['count', 'int'],
        'total_weight' => ['weight', 'float'],
        'total_discount' => ['discount', 'float'],
        'total_positions' => ['positions', 'int'],
    ];
    foreach ($map as $statusKey => [$totalKey, $type]) {
        if (!isset($status[$statusKey]) || !is_numeric($status[$statusKey])) {
            continue;
        }
        $total[$totalKey] = $type === 'int' ? (int) $status[$statusKey] : (float) $status[$statusKey];
    }
};

$formatTotalForDisplay = static function (array &$total, MiniShop3 $ms3): void {
    $total['cost_formatted'] = $ms3->format->price($total['cost'], true);
    $total['weight_formatted'] = $ms3->format->weightWithUnit($total['weight']);
};

/**
 * Single output tail for every path (#803): return=data, chunk render,
 * manager-only showLog and toPlaceholder. The empty-cart branches used to
 * return the chunk directly, so an empty cart never reached toPlaceholder
 * or showLog — the placeholder stayed empty and the HTML leaked into the
 * call site.
 */
$renderOutput = static function (array $outputData) use ($modx, $pdoFetch, $tpl, $return, $toPlaceholder, $showLog): array|string|null {
    // Non-tpl returns (including data and legacy custom modes) stay arrays.
    // toPlaceholder is still honored so the placeholder is never left empty.
    if ($return !== 'tpl') {
        if (!empty($toPlaceholder)) {
            $modx->setPlaceholder($toPlaceholder, $outputData);
        }

        return $outputData;
    }

    $output = $pdoFetch->getChunk($tpl, $outputData);

    // Untyped scope keeps the runtime guard meaningful for MODX variants
    // where modX::$user may be uninitialized (#803).
    $hasManagerSession = static function (mixed $modx): bool {
        return isset($modx->user) && $modx->user->hasSessionContext('mgr');
    };
    if ($hasManagerSession($modx) && !empty($showLog)) {
        $output .= '<pre class="msCartLog">' . print_r($pdoFetch->getTime(), true) . '</pre>';
    }

    if (!empty($toPlaceholder)) {
        $modx->setPlaceholder($toPlaceholder, $output);

        return null;
    }

    return $output;
};

if (empty($status['total_count']) || empty($cart)) {
    // Empty cart: skip the product query, but still go through the common
    // output tail so toPlaceholder/showLog/return keep working (#803).
    $applyStatusToTotal($total, $status);
    $formatTotalForDisplay($total, $ms3);

    return $renderOutput(compact('total', 'products', 'status'));
}

// Select cart products.
// Intentionally no CatalogResourceGroupVisibility filter here (#681 review):
// validateProduct() already gated add-to-cart; lines stay visible in the draft
// even if the product is closed later. Listing/resource cache staleness is #717.
$where = [
    'msProduct.id:IN' => [],
];
foreach ($cart as $entry) {
    $where['msProduct.id:IN'][] = $entry['product_id'];
}
$where['msProduct.id:IN'] = array_unique($where['msProduct.id:IN']);

// Include products properties
$leftJoin = [
    'Data' => [
        'class' => msProductData::class,
    ],
    'Vendor' => [
        'class' => msVendor::class,
        'on' => 'Data.vendor_id = Vendor.id',
    ],
];

// Select columns
$select = [
    'msProduct' => !empty($includeContent)
        ? $modx->getSelectColumns(msProduct::class, 'msProduct')
        : $modx->getSelectColumns(msProduct::class, 'msProduct', '', ['content'], true),
    'Data' => $modx->getSelectColumns(msProductData::class, 'Data', '', ['id'], true),
    'Vendor' => $modx->getSelectColumns(msVendor::class, 'Vendor', 'vendor.', ['id'], true),
];

// Include products thumbnails
if (!empty($includeThumbs)) {
    $thumbs = array_map('trim', explode(',', $includeThumbs));
    if (!empty($thumbs[0])) {
        foreach ($thumbs as $thumb) {
            $leftJoin[$thumb] = [
                'class' => msProductFile::class,
                'on' => ProductThumbnailJoin::buildLeftJoinOn($modx, $thumb, $thumb),
            ];
            $select[$thumb] = "`{$thumb}`.url as '{$thumb}'";
        }
        $pdoFetch->addTime('Included list of thumbnails: <b>' . implode(', ', $thumbs) . '</b>.');
    }
}

// Add user parameters
foreach (['where', 'leftJoin', 'select'] as $v) {
    if (!empty($scriptProperties[$v])) {
        $tmp = $scriptProperties[$v];
        if (!is_array($tmp)) {
            $tmp = json_decode($tmp, true);
        }
        if (is_array($tmp)) {
            $$v = array_merge($$v, $tmp);
        }
    }
    unset($scriptProperties[$v]);
}
$pdoFetch->addTime('Conditions prepared');

$default = [
    'class' => msProduct::class,
    'where' => $where,
    'leftJoin' => $leftJoin,
    'select' => $select,
    'groupby' => 'msProduct.id',
    'limit' => 0,
    'return' => 'data',
    'nestedChunkPrefix' => 'ms3_',
];
if ($return === 'tpl') {
    unset($scriptProperties['return']);
}
// Merge all properties and run!
$pdoFetch->setConfig(array_merge($default, $scriptProperties), false);

$tmp = $pdoFetch->run();
$rows = [];
foreach ($tmp as $row) {
    $rows[$row['id']] = $row;
}
// Process products in cart
foreach ($cart as $key => $entry) {
    if (!isset($rows[$entry['product_id']])) {
        continue;
    }
    $product = array_merge($rows[$entry['product_id']], $entry);

    $old_price = $product['old_price'];
    if ($product['price'] > $entry['price'] && empty($product['old_price'])) {
        $old_price = $product['price'];
    }
    $discount_price = $old_price > 0 ? $old_price - $entry['price'] : 0;

    $linePrice = (float)$entry['price'];
    $lineWeight = (float)$entry['weight'];
    $oldPriceNum = (float)$old_price;
    $discountPriceNum = (float)$discount_price;

    $product['price'] = $linePrice;
    $product['weight'] = $lineWeight;
    $product['old_price'] = $oldPriceNum;
    $product['discount_price'] = $discountPriceNum;
    $product['discount_cost'] = (float)$entry['count'] * $discountPriceNum;

    // Pre-formatted fields with currency/unit for display in chunks
    $product['old_cost'] = $oldPriceNum > 0 ? (float)$entry['count'] * $oldPriceNum : 0.0;
    $product['price_formatted'] = $ms3->format->price($linePrice, true);
    $product['old_price_formatted'] = $oldPriceNum > 0 ? $ms3->format->price($oldPriceNum, true) : '';
    $product['cost_formatted'] = $ms3->format->price($entry['count'] * $linePrice, true);
    $product['old_cost_formatted'] = $oldPriceNum > 0 ? $ms3->format->price($entry['count'] * $oldPriceNum, true) : '';
    $product['discount_price_formatted'] = $discountPriceNum > 0 ? $ms3->format->price($discountPriceNum, true) : '';
    $product['discount_cost_formatted'] = $discountPriceNum > 0 ? $ms3->format->price($entry['count'] * $discountPriceNum, true) : '';
    $product['weight_formatted'] = $ms3->format->weightWithUnit($lineWeight);

    // Additional properties of product in cart
    if (!empty($entry['options']) && is_array($entry['options'])) {
        $product['options'] = $entry['options'];
        foreach ($entry['options'] as $option => $value) {
            $product['option_' . $option] = $value;
        }
    }

    // Add option values
    $options = $modx->call(msProductOption::class, 'loadOptions', [$modx, $product['product_id']]);
    $products[] = array_merge($product, $options);

    // Count total
    $total['count'] += $entry['count'];
    $total['cost'] += $entry['count'] * $entry['price'];
    $total['weight'] += $entry['count'] * $entry['weight'];
    $total['discount'] += $entry['count'] * $discount_price;
    $total['positions']++;
}

$applyStatusToTotal($total, $status);
$formatTotalForDisplay($total, $ms3);

$outputData = [
    'total' => $total,
    'products' => $products,
    'status' => $status,
];

return $renderOutput($outputData);
