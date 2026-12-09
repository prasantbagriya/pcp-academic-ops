<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

final class ListPagination
{
    /**
     * Slice an already-filtered list using optional `?page=&per_page=` query parameters.
     * When neither parameter is supplied, returns the full list while still attaching accurate `meta`.
     *
     * @template TItem
     *
     * @param  array<int, TItem>  $items
     * @return array{
     *     items: array<int, TItem>,
     *     meta: array{current_page: int, last_page: int, per_page: int, total: int, paginated: bool}
     * }
     */
    public static function slice(array $items, Request $request, int $defaultPerPage = 20): array
    {
        $values = array_values($items);
        $total = count($values);
        $isPaginated = $request->filled('page') || $request->filled('per_page');

        if (! $isPaginated) {
            return [
                'items' => $values,
                'meta' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => max(1, $total),
                    'total' => $total,
                    'paginated' => false,
                ],
            ];
        }

        $perPage = max(1, min(100, (int) $request->query('per_page', $defaultPerPage)));
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($lastPage, max(1, (int) $request->query('page', 1)));
        $offset = ($page - 1) * $perPage;

        return [
            'items' => array_slice($values, $offset, $perPage),
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
                'paginated' => true,
            ],
        ];
    }
}
