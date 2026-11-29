<?php

declare(strict_types=1);

namespace MiniShop3\Services\Cart;

use MiniShop3\Model\msOrder;
use MiniShop3\Services\Inventory\InventoryKey;
use MiniShop3\Services\Inventory\InventoryServiceInterface;
use MiniShop3\Utils\EventGate;
use MODX\Revolution\modX;

/**
 * Cart-level stock guard (#809).
 *
 * Kept in core (not a shipped plugin): plugin code is overwritten on package
 * upgrade, while a DI service and a configuration setting survive it. The
 * guard never reserves stock — it only rejects a quantity increase that
 * exceeds what the inventory service reports as available.
 */
class CartInventoryGuard
{
    public function __construct(
        private readonly modX $modx,
        private readonly InventoryServiceInterface $inventory,
    ) {
    }

    /**
     * @param array<string, array<string, mixed>> $cart
     * @return array{
     *     allowed: bool,
     *     count: int,
     *     available: float,
     *     in_cart: float,
     *     product_id: int,
     *     product_key: string,
     *     reason: string,
     *     message: string
     * }
     */
    public function check(
        msOrder $draft,
        array $cart,
        int $productId,
        string $productKey,
        int $requested,
        int $oldCount = 0,
    ): array {
        $available = 0.0;
        $inCart = 0.0;
        $enabled = $this->enabled();

        if ($enabled) {
            $available = $this->inventory->getAvailable(new InventoryKey($productId));
            foreach ($cart as $key => $row) {
                if ($key === $productKey) {
                    continue;
                }
                if ((int) ($row['product_id'] ?? 0) === $productId) {
                    $inCart += (float) ($row['count'] ?? 0);
                }
            }
        }

        // Decreasing is always allowed: stock may have dropped while the item
        // was already in the cart (#809).
        $allowed = !$enabled
            || $requested <= $oldCount
            || $requested + $inCart <= $available;
        $reason = $allowed ? 'ok' : 'insufficient';
        $message = '';

        if ($enabled) {
            $event = EventGate::invokeRaw($this->modx, 'msOnCartInventoryCheck', [
                'msOrder' => $draft,
                'product_id' => $productId,
                'product_key' => $productKey,
                'requested' => $requested,
                'in_cart' => $inCart,
                'available' => $available,
                'allowed' => $allowed,
            ]);

            // `false` and 'cancel' are cancellation signals, not lexicon keys.
            $message = EventGate::normalizeMessage($event['result']);
            if ($event['cancelled'] || $message !== '') {
                return [
                    'allowed' => false,
                    'count' => $requested,
                    'available' => $available,
                    'in_cart' => $inCart,
                    'product_id' => $productId,
                    'product_key' => $productKey,
                    'reason' => 'event',
                    'message' => $message,
                ];
            }

            $data = $event['returnedValues'];
            if (array_key_exists('allowed', $data)) {
                $allowed = (bool) $data['allowed'];
                $reason = $allowed ? 'ok' : 'event';
            }
            if (isset($data['count'])) {
                $requested = (int) $data['count'];
            }
        }

        return [
            'allowed' => $allowed,
            'count' => $requested,
            'message' => $message,
            'available' => $available,
            'in_cart' => $inCart,
            'product_id' => $productId,
            'product_key' => $productKey,
            'reason' => $reason,
        ];
    }

    private function enabled(): bool
    {
        return (bool) $this->modx->getOption('ms3_inventory_enabled', null, false)
            && (bool) $this->modx->getOption('ms3_inventory_cart_check', null, true);
    }
}
