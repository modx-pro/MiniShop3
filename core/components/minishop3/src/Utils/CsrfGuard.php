<?php

declare(strict_types=1);

namespace MiniShop3\Utils;

/**
 * CSRF для cookie-аутентифицированных запросов Web API.
 */
final class CsrfGuard
{
    private function __construct()
    {
    }

    /**
     * Методы, меняющие состояние.
     */
    public static function isMutationMethod(string $method): bool
    {
        return in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true);
    }

    /**
     * Мутация с аутентификацией по cookie допустима, если она с того же
     * origin или несёт X-Requested-With.
     *
     * Кросс-сайтовая форма не умеет ставить заголовок, а fetch с ним уходит
     * в preflight, который решает CORS. Без этой проверки SameSite=None
     * (нужный headless-витрине) открывает мутации чужим сайтам.
     */
    public static function allowsCookieMutation(
        string $method,
        string $origin,
        string $host,
        bool $hasRequestedWith
    ): bool {
        if (!self::isMutationMethod($method)) {
            return true;
        }

        if ($hasRequestedWith) {
            return true;
        }

        if ($origin === '' || $host === '') {
            return false;
        }

        $originHost = parse_url($origin, PHP_URL_HOST);

        return is_string($originHost) && strcasecmp($originHost, $host) === 0;
    }
}
