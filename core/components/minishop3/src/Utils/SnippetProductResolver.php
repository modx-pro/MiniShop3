<?php

namespace MiniShop3\Utils;

use MiniShop3\Model\msProduct;

/**
 * Resolve a snippet's &product parameter (id or object) without casting an
 * arbitrary object to int (#858).
 */
final class SnippetProductResolver
{
    /**
     * Current resource from a possibly missing resource context (#858).
     *
     * @param mixed $modx modX instance or a lightweight test double
     */
    public static function currentResource($modx): mixed
    {
        return is_object($modx) ? ($modx->resource ?? null) : null;
    }

    /** @param mixed $product */
    public static function resolveId($product): int
    {
        if ($product instanceof msProduct) {
            return (int) $product->get('id');
        }
        if (is_object($product)) {
            return method_exists($product, 'get') ? (int) $product->get('id') : 0;
        }

        return is_scalar($product) ? (int) $product : 0;
    }
}
