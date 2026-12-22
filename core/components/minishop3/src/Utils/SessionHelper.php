<?php

namespace MiniShop3\Utils;

/**
 * PHP session bootstrap for MiniShop3 customer/cart flows.
 */
class SessionHelper
{
    public static function ensureActive(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        if (session_status() === PHP_SESSION_DISABLED) {
            error_log('[MiniShop3] SessionHelper: PHP sessions are disabled');
            return;
        }

        session_start();
    }

    /**
     * Сменить идентификатор сессии при смене личности.
     *
     * Иначе зафиксированный PHPSESSID продолжает жить после того, как в
     * сессию попал токен покупателя, и атакующий читает её без cookie.
     */
    public static function regenerateId(): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE || headers_sent()) {
            error_log('[MiniShop3] SessionHelper: cannot regenerate session id (inactive session or headers sent)');

            return false;
        }

        return session_regenerate_id(true);
    }
}
