<?php

declare(strict_types=1);

namespace MiniShop3\Services\Frontend;

/**
 * Нужно ли подключать фронтенд-ассеты MiniShop3 на текущей странице.
 *
 * Плагин OnLoadWebDocument вызывается на каждой странице витрины, поэтому
 * без проверки CSS/JS (включая AuthUI) грузились даже там, где MiniShop3
 * не используется. Режим задаётся настройкой ms3_frontend_assets_mode:
 * - always (по умолчанию, обратная совместимость) - подключать всегда;
 * - auto - только если страница упоминает MiniShop3;
 * - never - не подключать (ассеты добавляются вручную).
 */
final class FrontendAssetsPolicy
{
    public const MODE_ALWAYS = 'always';
    public const MODE_AUTO = 'auto';
    public const MODE_NEVER = 'never';

    /**
     * Сниппеты компонента: их вызов на странице означает, что ассеты нужны.
     *
     * @var list<string>
     */
    public const SNIPPETS = [
        'msProducts',
        'msCart',
        'msGallery',
        'msOptions',
        'msCustomer',
        'msOrder',
        'msGetOrder',
        'msProductOptions',
        'msOrderTotal',
    ];

    private function __construct()
    {
    }

    /**
     * Неизвестное значение трактуется как always: молча отключить ассеты
     * на витрине хуже, чем подключить лишние.
     */
    public static function normalizeMode(mixed $mode): string
    {
        $mode = is_string($mode) ? strtolower(trim($mode)) : '';

        return match ($mode) {
            self::MODE_AUTO => self::MODE_AUTO,
            self::MODE_NEVER => self::MODE_NEVER,
            default => self::MODE_ALWAYS,
        };
    }

    /**
     * Решение по режиму и содержимому страницы.
     */
    public static function shouldRegister(string $mode, string $content, string $templateContent = ''): bool
    {
        return match (self::normalizeMode($mode)) {
            self::MODE_NEVER => false,
            self::MODE_AUTO => self::pageUsesMiniShop3($content . "\n" . $templateContent),
            default => true,
        };
    }

    /**
     * Есть ли на странице след MiniShop3: вызов сниппета ([[!msCart]]),
     * глобальный конфиг (ms3Config) или ms3-разметка (класс ms3-order).
     *
     * @param string $markup содержимое ресурса/шаблона/чанка, не готовый HTML
     */
    public static function pageUsesMiniShop3(string $markup): bool
    {
        if (preg_match('/\bms3/i', $markup) === 1) {
            return true;
        }

        foreach (self::SNIPPETS as $snippet) {
            if (preg_match('/\[\[\s*!?\s*' . preg_quote($snippet, '/') . '\b/i', $markup) === 1) {
                return true;
            }
        }

        return false;
    }
}
