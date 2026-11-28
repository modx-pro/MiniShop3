<?php

/**
 * #813: product card availability (badge and schema.org itemprop) follows stock,
 * not product weight. Zero stock remains backorderable, matching the "Под заказ"
 * badge and the default inventory-off policy.
 *
 * Standalone (no MODX). Run: php tests/ProductCardAvailabilityContractTest.php
 */

declare(strict_types=1);

$component = dirname(__DIR__);

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

$assertTrue = static function (bool $condition, string $case) use ($fail): void {
    if (!$condition) {
        $fail($case);
    }
};

$chunk = (string) file_get_contents($component . '/elements/chunks/ms3_products_row.tpl');

/** Slice between structural anchors; a missing anchor must fail, not slice from byte 0. */
$slice = static function (string $text, string $start, string $end, string $label) use ($assertTrue): string {
    $from = strpos($text, $start);
    $assertTrue($from !== false, "missing start anchor for {$label}");
    $to = strpos($text, $end, $from + strlen($start));
    $assertTrue($to !== false, "missing end anchor for {$label}");

    return substr($text, $from, $to - $from);
};

/** Split a Fenom if/else into its two branch bodies. */
$branches = static function (string $text, string $label) use ($fail): array {
    if (!preg_match('/\{if\s+[^}]+\}(.*?)\{else\}(.*?)\{\/if\}/s', $text, $matches)) {
        $fail("missing if/else branches for {$label}");
    }

    return [$matches[1], $matches[2]];
};

$badge = $slice(
    $chunk,
    '<div class="position-absolute top-0 start-0 m-2">',
    '<div class="position-absolute top-0 end-0 m-2',
    'availability badge'
);
$assertTrue(str_contains($badge, '{if $stock? && $stock >= 1}'), 'availability badge uses guarded stock');
$assertTrue(!str_contains($badge, '$weight'), 'availability badge ignores weight');
[$inStockBadge, $backorderBadge] = $branches($badge, 'availability badge');
$assertTrue(str_contains($inStockBadge, 'В наличии'), 'in-stock badge kept in the true branch');
$assertTrue(str_contains($backorderBadge, 'Под заказ'), 'backorder badge kept in the else branch');

$offer = $slice($chunk, 'itemprop="offers"', '<link itemprop="url"', 'schema.org offer');
[$inStock, $backorder] = $branches($offer, 'schema.org availability');
$assertTrue(str_contains($inStock, 'http://schema.org/InStock'), 'in-stock branch emits InStock');
$assertTrue(str_contains($backorder, 'http://schema.org/BackOrder'), 'zero-stock branch emits BackOrder');
$assertTrue(!str_contains($offer, 'OutOfStock'), 'zero stock is orderable, not OutOfStock (#813 review)');
$assertTrue(str_contains($offer, '{if $stock? && $stock >= 1}'), 'availability itemprop is guarded on stock');

$weightBlock = $slice(
    $chunk,
    '<div class="d-flex flex-wrap gap-2 product-meta">',
    '1-3 дня',
    'weight block'
);
$assertTrue(str_contains($weightBlock, '{if $weight > 0?}'), 'weight display still uses weight');

fwrite(STDOUT, "OK ProductCardAvailabilityContractTest\n");
exit(0);
