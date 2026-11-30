<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Query;

use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Pagination\AbstractCursorPaginator;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;

/**
 * JSON:API `links` and `meta` for collections paginated by ApiQuery, using `page[...]`
 * parameters and keeping the request's other query parameters. Collections paginated any other
 * way keep Laravel's default pagination information.
 *
 * @internal
 */
final class PaginationLinks
{
    /**
     * @return array{links: array<string, string|null>, meta: array<string, mixed>}|null
     */
    public static function for(mixed $collection, Request $request): ?array
    {
        $paginator = $collection instanceof ResourceCollection ? $collection->resource : null;
        // The client's own names, which ApiQuery may have translated to the latest version's.
        $query = $request->attributes->get(ApiQuery::CLIENT_QUERY);
        $query = Arr::except(is_array($query) ? $query : $request->query(), 'page');

        if ($paginator instanceof AbstractCursorPaginator && $paginator->getCursorName() === ApiQuery::PAGINATOR) {
            $url = self::url($paginator->path(), $query, ['size' => $paginator->perPage()]);
            $cursor = fn (?Cursor $cursor, string $key): ?string => $cursor === null ? null : $url([$key => $cursor->encode()]);

            return [
                'links' => [
                    'first' => $url([]),
                    'prev' => $cursor($paginator->previousCursor(), 'before'),
                    'next' => $cursor($paginator->nextCursor(), 'after'),
                ],
                'meta' => ['page' => ['size' => $paginator->perPage()]],
            ];
        }

        if ($paginator instanceof AbstractPaginator && $paginator instanceof Paginator && $paginator->getPageName() === ApiQuery::PAGINATOR) {
            $url = self::url($paginator->path(), $query, ['size' => $paginator->perPage()]);
            $current = $paginator->currentPage();
            $total = $paginator instanceof LengthAwarePaginator;

            return [
                'links' => array_filter([
                    'first' => $url(['number' => 1]),
                    'prev' => $current > 1 ? $url(['number' => $current - 1]) : null,
                    'next' => $paginator->hasMorePages() ? $url(['number' => $current + 1]) : null,
                    'last' => $total ? $url(['number' => $paginator->lastPage()]) : false,
                ], fn (mixed $link): bool => $link !== false),
                'meta' => ['page' => array_filter([
                    'number' => $current,
                    'size' => $paginator->perPage(),
                    'total' => $total ? $paginator->total() : null,
                ], fn (mixed $value): bool => $value !== null)],
            ];
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $query
     * @param  array<string, int>  $page
     * @return \Closure(array<string, int|string>): string
     */
    private static function url(?string $path, array $query, array $page): \Closure
    {
        return fn (array $parameters): string => $path.'?'.Arr::query([...$query, 'page' => [...$page, ...$parameters]]);
    }
}
