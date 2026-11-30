<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Query;

use Closure;
use FusionStack\Laravel\Auth\ApiClient;
use FusionStack\Laravel\Errors\ApiErrorCode;
use FusionStack\Laravel\Errors\ApiException;
use FusionStack\Laravel\Versioning\ApiVersion;
use FusionStack\Laravel\Versioning\RequestContext;
use FusionStack\Laravel\Versioning\ResponseContext;
use FusionStack\Laravel\Versioning\Transformer;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * The query behind a JSON:API endpoint: which includes, sparse fieldsets, filters and sorts
 * clients may use, and how results are paginated. Anything not listed is rejected with a 400
 * error naming the query parameter. Clients pinned to an older version use that version's names
 * for types, fields, filters, sorts and includes; the version changes translate them, so the
 * lists here use the latest names. Inject a subclass into a controller action:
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

    /**
     * The request attribute holding the query string as the client sent it, before translation
     * to the latest version's names. Page links use it.
     */
    public const string CLIENT_QUERY = 'fusion-stack.client-query';

    private const array OPERATORS = ['eq' => '=', 'ne' => '!=', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<=', 'in' => 'in'];

    /** @var class-string<TModel> */
    protected string $model;

    /**
     * The resource type the endpoint returns, for translating query parameters for clients
     * pinned to older versions. Null derives it from the model, as JsonApiResource does.
     */
    protected ?string $type = null;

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

    /** Set when version changes apply to the client's pinned version. */
    private ?Transformer $transformer = null;

    private ?ApiVersion $version = null;

    public function __construct(
        protected readonly Request $request,
        private readonly Repository $config,
        private readonly Container $container,
    ) {
        $version = $request->attributes->get(ApiVersion::class);

        if ($version instanceof ApiVersion && ($transformer = $container->make(Transformer::class))->hasChangesAfter($version)) {
            $this->transformer = $transformer;
            $this->version = $version;
            $this->translateQuery();
        }
    }

    /**
     * Restrict the query to the records the caller may see, such as by account or tenant.
     * Applied before filters, sorts and pagination, so no query parameter can reach past it.
     *
     * @param  Builder<TModel>  $query
     * @param  ?ApiClient  $client  Null for a guest.
     */
    protected function scope(Builder $query, ?ApiClient $client): void {}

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
     * What clients may ask for, in the latest version's names. The OpenAPI generator reads it.
     *
     * @return array{model: class-string<TModel>, type: string, includes: list<string>, fields: array<string, list<string>>, filters: array<string, list<string>>, sorts: list<string>, default_sort: string, pagination: string, with_total: bool}
     */
    public function describe(): array
    {
        $filters = [];

        foreach ($this->filters as $name => $definition) {
            $filters[$name] = is_string($definition) ? $this->filter($definition)->operators() : $definition;
        }

        return [
            'model' => $this->model,
            'type' => $this->type(),
            'includes' => $this->includes,
            'fields' => $this->fields,
            'filters' => $filters,
            'sorts' => $this->sorts,
            'default_sort' => $this->defaultSort,
            'pagination' => $this->pagination,
            'with_total' => $this->withTotal,
        ];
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
        $this->scope($query, ApiClient::current($this->request));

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
                throw $this->error(ApiErrorCode::InvalidInclude, 'include', "[{$this->translatePath($path, false)}] is nested more than {$maxDepth} levels deep.");
            }

            if ($path === '' || ! $this->allowsInclude($path)) {
                throw $this->error(ApiErrorCode::InvalidInclude, 'include', "[{$this->translatePath($path, false)}] cannot be included."
                    .$this->available(array_map(fn (string $path): string => $this->translatePath($path, false), $this->includes)));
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
            $type = (string) $type;
            $clientType = $this->clientName($type);
            $parameter = "fields[{$clientType}]";
            $allowed = $this->fields[$type] ?? null;

            if ($allowed === null) {
                throw $this->error(ApiErrorCode::InvalidFieldset, $parameter, "[{$clientType}] has no fields to select."
                    .$this->available(array_map(fn (string $type): string => $this->clientName($type), array_keys($this->fields))));
            }

            if (! is_string($fields)) {
                throw $this->error(ApiErrorCode::InvalidFieldset, $parameter, 'Use fields[type]=a,b.');
            }

            foreach ($fields === '' ? [] : explode(',', $fields) as $field) {
                if (! in_array($field, $allowed, true)) {
                    throw $this->error(ApiErrorCode::InvalidFieldset, $parameter, "[{$this->clientName($type, $field)}] is not a field of {$clientType}."
                        .$this->available(array_map(fn (string $field): string => $this->clientName($type, $field), $allowed)));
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
            $clientName = $this->clientName($this->type(), $name);
            $definition = $this->filters[$name] ?? null;

            if ($definition === null) {
                throw $this->error(ApiErrorCode::InvalidFilter, "filter[{$clientName}]", "[{$clientName}] is not a filter."
                    .$this->available(array_map(fn (string $name): string => $this->clientName($this->type(), $name), array_keys($this->filters))));
            }

            $filter = is_string($definition) ? $this->filter($definition) : null;
            $operators = $filter?->operators() ?? (array) $definition;

            foreach (is_array($conditions) ? $conditions : ['eq' => $conditions] as $operator => $value) {
                $operator = (string) $operator;
                $parameter = is_array($conditions) ? "filter[{$clientName}][{$operator}]" : "filter[{$clientName}]";

                if (! in_array($operator, $operators, true)) {
                    throw $this->error(ApiErrorCode::InvalidFilter, $parameter, "[{$clientName}] does not support [{$operator}].".$this->available($operators));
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
                throw $this->error(ApiErrorCode::InvalidSort, 'sort', "Results cannot be sorted by [{$this->clientName($this->type(), $column)}]."
                    .$this->available(array_map(fn (string $column): string => $this->clientName($this->type(), $column), $this->sorts)));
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
     * Rewrite the query string from the names the client's version uses to the latest names, so
     * this class and the JsonApiResource reading `fields` and `include` see only the latest names.
     * Runs once per request.
     */
    private function translateQuery(): void
    {
        if ($this->request->attributes->has(self::CLIENT_QUERY)) {
            return;
        }

        $query = $this->request->query->all();
        $this->request->attributes->set(self::CLIENT_QUERY, $query);
        $type = $this->clientName($this->type());
        $field = fn (string $type): Closure => fn (string $field): string => $this->latestName($type, $field)[1] ?? $field;

        if (is_array($query['fields'] ?? null)) {
            $fieldsets = [];

            foreach ($query['fields'] as $fieldsType => $fields) {
                $fieldsType = (string) $fieldsType;
                $fieldsets[$this->latestName($fieldsType)[0]] = is_string($fields) ? self::mapList($fields, $field($fieldsType)) : $fields;
            }

            $query['fields'] = $fieldsets;
        }

        if (is_string($query['sort'] ?? null)) {
            $query['sort'] = self::mapList($query['sort'], fn (string $sort): string => str_starts_with($sort, '-')
                ? '-'.$field($type)(substr($sort, 1))
                : $field($type)($sort));
        }

        if (is_array($query['filter'] ?? null)) {
            $query['filter'] = array_combine(
                array_map(fn (int|string $name): string => $field($type)((string) $name), array_keys($query['filter'])),
                $query['filter'],
            );
        }

        if (is_string($query['include'] ?? null)) {
            $query['include'] = self::mapList($query['include'], fn (string $path): string => $this->translatePath($path, true));
        }

        $this->request->query->replace($query);
    }

    /**
     * Translate an include path between the client's names and the latest names, one segment at
     * a time, following the model's relationships to learn each segment's resource type.
     */
    private function translatePath(string $path, bool $toLatest): string
    {
        $model = new $this->model;
        $type = $this->type();
        $translated = [];
        $latest = [];

        foreach (explode('.', $path) as $segment) {
            if ($model === null) {
                $translated[] = $segment;

                continue;
            }

            $name = $toLatest
                ? $this->latestName($this->clientName($type), $segment)[1] ?? $segment
                : $this->clientName($type, $segment);
            $translated[] = $name;
            $latest[] = $toLatest ? $name : $segment;
            $model = $this->related($model, implode('.', $latest));
            $type = $model === null ? $type : self::typeOf($model);
        }

        return implode('.', $translated);
    }

    /**
     * The model at the end of an include path, using the latest names. Only allowed paths are
     * followed, so a client cannot make this call an arbitrary model method.
     */
    private function related(Model $model, string $path): ?Model
    {
        $method = Str::afterLast($path, '.');

        if (! $this->allowsInclude($path) || ! method_exists($model, $method)) {
            return null;
        }

        $relation = $model->{$method}();

        return $relation instanceof Relation ? $relation->getRelated() : null;
    }

    private function allowsInclude(string $path): bool
    {
        return array_any($this->includes, fn (string $allowed): bool => $allowed === $path || str_starts_with($allowed, $path.'.'));
    }

    private function type(): string
    {
        return $this->type ?? self::typeOf(new $this->model);
    }

    private static function typeOf(Model $model): string
    {
        $alias = Relation::getMorphAlias($model::class);

        return Str::of($alias !== $model::class ? (string) $alias : class_basename($model))->snake()->pluralStudly()->toString();
    }

    /**
     * The latest names for a type, and optionally one of its fields, named as the client's version
     * names them.
     *
     * @return array{string, string|null}
     */
    private function latestName(string $type, ?string $field = null): array
    {
        return $this->transformer === null || $this->version === null
            ? [$type, $field]
            : $this->transformer->upgradeName(new RequestContext($this->request, $this->version), $type, $field);
    }

    /**
     * The client's version's name for a type, or for one of its fields when $field is given, from
     * the latest names. Errors use it.
     */
    private function clientName(string $type, ?string $field = null): string
    {
        if ($this->transformer === null || $this->version === null) {
            return $field ?? $type;
        }

        [$type, $field] = $this->transformer->downgradeName(new ResponseContext($this->request, $this->version, 400), $type, $field);

        return $field ?? $type;
    }

    /**
     * Map each entry of a comma-separated list, keeping empty entries for validation to reject.
     *
     * @param  Closure(string): string  $map
     */
    private static function mapList(string $list, Closure $map): string
    {
        return implode(',', array_map(fn (string $entry): string => $entry === '' ? '' : $map($entry), explode(',', $list)));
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
