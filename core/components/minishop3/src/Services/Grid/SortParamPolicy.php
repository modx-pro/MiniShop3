<?php

declare(strict_types=1);

namespace MiniShop3\Services\Grid;

/**
 * Разбор параметров сортировки из запроса.
 *
 * xPDO::sortby() пропускает выражения (подзапросы, IF, CASE), отсекая лишь
 * явные маркеры вроде UNION и SLEEP, поэтому колонка и направление должны
 * валидироваться до попадания в ORDER BY.
 */
final class SortParamPolicy
{
    private function __construct()
    {
    }

    /**
     * Колонка из запроса, только если она есть в известном списке.
     *
     * @param list<string> $availableColumns
     */
    public static function pickColumn(?string $requested, array $availableColumns, string $default): string
    {
        $requested = (string) $requested;

        return $requested !== '' && in_array($requested, $availableColumns, true)
            ? $requested
            : $default;
    }

    /**
     * Направление сортировки: только ASC или DESC.
     */
    public static function direction(?string $direction): string
    {
        return strtoupper((string) $direction) === 'DESC' ? 'DESC' : 'ASC';
    }
}
