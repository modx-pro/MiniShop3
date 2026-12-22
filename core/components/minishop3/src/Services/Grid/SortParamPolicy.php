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
     * Колонка из запроса, только если это строка из известного списка.
     *
     * @param list<string> $availableColumns
     */
    public static function pickColumn(mixed $requested, array $availableColumns, string $default): string
    {
        if (!is_string($requested) || $requested === '' || !in_array($requested, $availableColumns, true)) {
            return $default;
        }

        return $requested;
    }

    /**
     * Направление сортировки: только ASC или DESC.
     */
    public static function direction(mixed $direction): string
    {
        return is_string($direction) && strtoupper($direction) === 'DESC' ? 'DESC' : 'ASC';
    }
}
