<?php

declare(strict_types=1);

namespace MiniShop3\Services\Order;

/**
 * Решение о доступе к просмотру заказа на витрине.
 *
 * Вынесено из сниппета msGetOrder, чтобы зафиксировать тестом главное:
 * гость (id 0) не получает доступ к чужому гостевому заказу по числовому id.
 */
final class OrderViewAccess
{
    private function __construct()
    {
    }

    /**
     * @param list<mixed> $sessionOrderIds id заказов, оформленных в этой сессии
     */
    public static function canView(
        int $orderId,
        array $sessionOrderIds,
        int $orderUserId,
        int $currentUserId,
        int $orderCustomerId,
        int $customerId,
        bool $isManager,
        bool $isUuidAccess
    ): bool {
        if ($isUuidAccess || $isManager) {
            return true;
        }

        if (in_array($orderId, array_map('intval', $sessionOrderIds), true)) {
            return true;
        }

        // Ноль означает «гость». Сравнивать id 0 с id 0 нельзя: иначе любой
        // анонимный посетитель откроет любой гостевой заказ перебором ?msorder=N.
        if ($currentUserId > 0 && $orderUserId === $currentUserId) {
            return true;
        }

        return $customerId > 0 && $orderCustomerId === $customerId;
    }
}
