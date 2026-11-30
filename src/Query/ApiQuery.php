<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Query;

use FusionStack\Laravel\Errors\ApiErrorCode;
use FusionStack\Laravel\Errors\ApiException;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * The query behind a JSON:API endpoint: which includes, sparse fieldsets, filters and sorts
 * clients may use, and how results are paginated. Anything not listed is rejected with a 400
 * error naming the query parameter. Inject a subclass into a controller action:
 *
 *     public function index(OrderQuery $query) { return OrderResource::collection($query->paginate()); }
 *     public function show(OrderQuery $query, string $id) { return new OrderResource($query->find($id)); }
 *
 * @template TModel of Model
 */
abstract class ApiQuery
{
    /**
     * The paginator name the package's pagination links recognise. Clients use `page[...]`.
     */
    public const string PAGINATOR = 'fusion-stack-page';

    private const array OPERATORS = ['eq' => '=', 'ne' => '!=', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<=', 'in' => 'in'];

    /** @var class-string<TModel> */
    protected string $model;

    /**
     * Relationship paths clients may include, such as `customer` or `customer.orders`. Listing
     * a nested path allows its parents too. JsonApiResource loads included relationships in one
     * query per relationship, so includes cause no N+1 queries.
     *
     * @var list<string>
     */
    protected array $includes = [];

    /**
     * The fields clients may request with `fields[type]=a,b`, by resource type.
     *
     * @var array<string, list<string>>
     */
    protected array $fields = [];

    /**
     * Filters by name: the operators a column filter allows (eq, ne, gt, gte, lt, lte, in), or a
     * Filter class. `filter[status]=paid` uses eq; `filter[total][gte]=100` names the operator.
     *
     * @var array<string, list<string>|class-string<Filter>>
     */
    protected array $filters = [];

    /**
     * Columns clients may sort by with `sort=-created_at,name`.
     *
     * @var list<string>
     */
    protected array $sorts = [];

    /** The sort when the request has none, such as `-created_at`. Empty sorts by primary key. */
    protected string $defaultSort = '';

    /** `cursor` (page[size], page[after], page[before]) or `offset` (page[size], page[number]). */
    protected string $pagination = 'cursor';

    /** Offset pagination only: count the total, which costs a query. */
    protected bool $withTotal = false;

    public function __construct(
        protected readonly Request $request,
        private readonly Repository $config,
        private readonly Container $container,
    ) {}

    /**
     * Restrict the query to the records the caller may see. Applied before filters, sorts and
     * pagination, so no query parameter can reach past it.
     *
     * @param  Builder<TModel>  $query
     */
    protected function scope(Builder $query): void {}

    /**
     * The scoped, filtered and sorted query.
     *
     * @return Builder<TModel>
     */
    public function builder(): Builder
    {
        $query = $this->scoped();
        $this->applyFilters($query);
        $this->applySorts($query);

        return $query;
    }

    /**
     * @return CursorPaginator<int, TModel>|Paginator<int, TModel>
     */
    public function paginate(): CursorPaginator|Paginator
    {
        $page = $this->pageParameters();
        $size = $this->pageSize($page);
        $query = $this->builder();

        if ($this->pagination === 'offset') {
            $number = $this->pageNumber($page);

            return $this->withTotal
                ? $query->paginate($size, ['*'], self::PAGINATOR, $number)
                : $query->simplePaginate($size, ['*'], self::PAGINATOR, $number);
        }

        $cursor = $this->cursor($page);

        try {
            return $query->cursorPaginate($size, ['*'], self::PAGINATOR, $cursor);
        } catch (UnexpectedValueException $e) {
            // The cursor came from a request with a different sort.
            throw $this->error(ApiErrorCode::InvalidPage, $cursor?->pointsToNextItems() === false ? 'page[before]' : 'page[after]', 'The cursor does not match this sort. Start again from the first page.', $e);
        }
    }

    /**
     * Find one record within the scope.
     *
     * @return TModel
     */
    public function find(int|string $id): Model
    {
        return $this->scoped()->findOrFail($id);
    }

    /**
     * @return Builder<TModel>
     */
    private function scoped(): Builder
    {
        $this->validateFieldsets();
        $this->validateIncludes();

        $query = $this->model::query();
        $this->scope($query);

        return $query;
    }

    private function validateIncludes(): void
    {
        $include = $this->request->query('include');

        if ($include === null || $include === '') {
            return;
        }

        if (! is_string($include)) {
            throw $this->error(ApiErrorCode::InvalidInclude, 'include', 'Use include=a,b.c.');
        }

        /** @var int $maxDepth */
        $maxDepth = $this->config->get('api.query.max_include_depth', 3);

        foreach (explode(',', $include) as $path) {
            $path = trim($path);

            if (substr_count($path, '.') >= $maxDepth) {
                throw $this->error(ApiErrorCode::InvalidInclude, 'include', "[{$path}] is nested more than {$maxDepth} levels deep.");
            }

            $allowed = array_any($this->includes, fn (string $allowed): bool => $allowed === $path || str_starts_with($allowed, $path.'.'));

            if ($path === '' || ! $allowed) {
                throw $this->error(ApiErrorCode::InvalidInclude, 'include', "[{$path}] cannot be included.".$this->available($this->includes));
            }
        }
    }

    private function validateFieldsets(): void
    {
        $fieldsets = $this->request->query('fields');

        if ($fieldsets === null) {
            return;
        }

        if (! is_array($fieldsets)) {
            throw $this->error(ApiErrorCode::InvalidFieldset, 'fields', 'Use fields[type]=a,b.');
        }

        foreach ($fieldsets as $type => $fields) {
            $parameter = "fields[{$type}]";
            $allowed = $this->fields[$type] ?? null;

            if ($allowed === null) {
                throw $this->error(ApiErrorCode::InvalidFieldset, $parameter, "[{$type}] has no fields to select.".$this->available(array_keys($this->fields)));
            }

            if (! is_string($fields)) {
                throw $this->error(ApiErrorCode::InvalidFieldset, $parameter, 'Use fields[type]=a,b.');
            }

            foreach ($fields === '' ? [] : explode(',', $fields) as $field) {
                if (! in_array($field, $allowed, true)) {
                    throw $this->error(ApiErrorCode::InvalidFieldset, $parameter, "[{$field}] is not a field of {$type}.".$this->available($allowed));
                }
            }
        }
    }

    /**
     * @param  Builder<TModel>  $query
     */
    private function applyFilters(Builder $query): void
    {
        $filters = $this->request->query('filter');

        if ($filters === null) {
            return;
        }

        if (! is_array($filters)) {
            throw $this->error(ApiErrorCode::InvalidFilter, 'filter', 'Use filter[name]=value.');
        }

        foreach ($filters as $name => $conditions) {
            $name = (string) $name;
            $definition = $this->filters[$name] ?? null;

            if ($definition === null) {
                throw $this->error(ApiErrorCode::InvalidFilter, "filter[{$name}]", "[{$name}] is not a filter.".$this->available(array_keys($this->filters)));
            }

            $filter = is_string($definition) ? $this->filter($definition) : null;
            $operators = $filter?->operators() ?? (array) $definition;

            foreach (is_array($conditions) ? $conditions : ['eq' => $conditions] as $operator => $value) {
                $operator = (string) $operator;
                $parameter = is_array($conditions) ? "filter[{$name}][{$operator}]" : "filter[{$name}]";

                if (! in_array($operator, $operators, true)) {
                    throw $this->error(ApiErrorCode::InvalidFilter, $parameter, "[{$name}] does not support [{$operator}].".$this->available($operators));
                }

                if (! is_string($value)) {
                    throw $this->error(ApiErrorCode::InvalidFilter, $parameter, 'Filter values must be strings.');
                }

                if ($filter !== null) {
                    $filter->apply($query, $operator, $value);
                } elseif ($operator === 'in') {
                    $query->whereIn($query->qualifyColumn($name), explode(',', $value));
                } else {
                    $query->where($query->qualifyColumn($name), self::OPERATORS[$operator] ?? throw new InvalidArgumentException("Filter [{$name}] on ".static::class." lists unknown operator [{$operator}]."), $value);
                }
            }
        }
    }

    private function filter(string $class): Filter
    {
        $filter = $this->container->make($class);

        return $filter instanceof Filter ? $filter : throw new InvalidArgumentException("Filter [{$class}] on ".static::class.' does not implement '.Filter::class.'.');
    }

    /**
     * @param  Builder<TModel>  $query
     */
    private function applySorts(Builder $query): void
    {
        $sort = $this->request->query('sort');

        if ($sort !== null && ! is_string($sort)) {
            throw $this->error(ApiErrorCode::InvalidSort, 'sort', 'Use sort=a,-b.');
        }

        $key = $query->getModel()->getKeyName();
        $direction = 'asc';
        $sortedByKey = false;

        foreach (array_filter(explode(',', $sort ?? $this->defaultSort)) as $field) {
            $direction = str_starts_with($field, '-') ? 'desc' : 'asc';
            $column = ltrim($field, '-');

            if ($sort !== null && ! in_array($column, $this->sorts, true)) {
                throw $this->error(ApiErrorCode::InvalidSort, 'sort', "Results cannot be sorted by [{$column}].".$this->available($this->sorts));
            }

            $query->orderBy($query->qualifyColumn($column), $direction);
            $sortedByKey = $sortedByKey || $column === $key;
        }

        // Cursor pagination needs a unique order, so the primary key breaks ties.
        if (! $sortedByKey) {
            $query->orderBy($query->qualifyColumn($key), $direction);
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    private function pageParameters(): array
    {
        $page = $this->request->query('page', []);

        if (! is_array($page)) {
            throw $this->error(ApiErrorCode::InvalidPage, 'page', 'Use page[size] and '.($this->pagination === 'offset' ? 'page[number].' : 'page[after] or page[before].'));
        }

        $allowed = $this->pagination === 'offset' ? ['size', 'number'] : ['size', 'after', 'before'];

        foreach (array_keys($page) as $key) {
            if (! in_array($key, $allowed, true)) {
                throw $this->error(ApiErrorCode::InvalidPage, "page[{$key}]", "[{$key}] is not a page parameter here.".$this->available($allowed));
            }
        }

        return $page;
    }

    /**
     * @param  array<array-key, mixed>  $page
     */
    private function pageSize(array $page): int
    {
        /** @var int $default */
        $default = $this->config->get('api.query.page_size', 25);
        /** @var int $max */
        $max = $this->config->get('api.query.max_page_size', 100);

        if (! array_key_exists('size', $page)) {
            return $default;
        }

        $size = $page['size'];

        if (! is_string($size) || ! ctype_digit($size) || (int) $size < 1 || (int) $size > $max) {
            throw $this->error(ApiErrorCode::InvalidPage, 'page[size]', "The page size must be a whole number from 1 to {$max}.");
        }

        return (int) $size;
    }

    /**
     * @param  array<array-key, mixed>  $page
     */
    private function pageNumber(array $page): int
    {
        $number = $page['number'] ?? '1';

        if (! is_string($number) || ! ctype_digit($number) || (int) $number < 1) {
            throw $this->error(ApiErrorCode::InvalidPage, 'page[number]', 'The page number must be a whole number from 1.');
        }

        return (int) $number;
    }

    /**
     * @param  array<array-key, mixed>  $page
     */
    private function cursor(array $page): ?Cursor
    {
        if (isset($page['after'], $page['before'])) {
            throw $this->error(ApiErrorCode::InvalidPage, 'page[before]', 'Use page[after] or page[before], not both.');
        }

        foreach (['after' => true, 'before' => false] as $key => $pointsToNextItems) {
            if (! array_key_exists($key, $page)) {
                continue;
            }

            $decoded = is_string($page[$key]) ? Cursor::fromEncoded($page[$key]) : null;

            if ($decoded === null) {
                throw $this->error(ApiErrorCode::InvalidPage, "page[{$key}]", 'The cursor is not valid. Use the links from a previous response.');
            }

            return new Cursor(Arr::except($decoded->toArray(), '_pointsToNextItems'), $pointsToNextItems);
        }

        return null;
    }

    /**
     * @param  array<array-key, string>  $options
     */
    private function available(array $options): string
    {
        return $options === [] ? ' None are available.' : ' Available: '.implode(', ', $options).'.';
    }

    private function error(ApiErrorCode $code, string $parameter, string $detail, ?\Throwable $previous = null): ApiException
    {
        return new ApiException($code, $detail, parameter: $parameter, previous: $previous);
    }
}
