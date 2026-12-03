<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\ORM\QueryBuilder;

final class ListSort
{
    /** @param array<string, string> $columns */
    public static function sql(?string $sort, array $columns, string $fallback): string
    {
        $column = self::column($sort, $columns);
        if (null === $column) {
            return $fallback;
        }

        return $column.' '.self::direction($sort).' NULLS LAST, '.$fallback;
    }

    /** @param array<string, string> $columns */
    public static function apply(QueryBuilder $query, ?string $sort, array $columns): void
    {
        $column = self::column($sort, $columns);
        if (null === $column) {
            return;
        }
        if (!preg_match('/^[a-z]+\.[a-z][a-zA-Z]*$/D', $column)) {
            $query->addSelect($column.' AS HIDDEN table_sort');
            $column = 'table_sort';
        }

        $query->addOrderBy($column, self::direction($sort));
    }

    /** @param array<string, callable> $columns */
    public static function rows(array &$rows, ?string $sort, array $columns): void
    {
        $column = self::column($sort, $columns);
        if (null === $column) {
            return;
        }
        $factor = 'ASC' === self::direction($sort) ? 1 : -1;
        usort($rows, static function (array $left, array $right) use ($column, $factor): int {
            $a = $column($left);
            $b = $column($right);

            return null === $a || null === $b ? (null === $a) <=> (null === $b) : $factor * strnatcmp(mb_strtolower((string) $a), mb_strtolower((string) $b));
        });
    }

    private static function column(?string $sort, array $columns): mixed
    {
        return $columns[ltrim($sort ?? '', '-')] ?? null;
    }

    private static function direction(?string $sort): string
    {
        return str_starts_with($sort ?? '', '-') ? 'DESC' : 'ASC';
    }
}
