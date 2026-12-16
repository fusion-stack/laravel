<?php

namespace FusionStack\Laravel\OpenApi;

use BackedEnum;
use Closure;
use Faker\Generator as FakerGenerator;
use FusionStack\Laravel\Auth\RequiresScope;
use FusionStack\Laravel\Errors\ApiErrorCode;
use FusionStack\Laravel\Errors\ErrorCode;
use FusionStack\Laravel\Errors\ExceptionRenderer;
use FusionStack\Laravel\Http\RouteAttributes;
use FusionStack\Laravel\Query\ApiQuery;
use FusionStack\Laravel\Versioning\ApiVersion;
use FusionStack\Laravel\Versioning\LegacyAction;
use FusionStack\Laravel\Versioning\ResponseContext;
use FusionStack\Laravel\Versioning\Transformer;
use FusionStack\Laravel\Versioning\VersionRegistry;
use FusionStack\Laravel\Versioning\VersionResolver;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;
use Throwable;

/**
 * Builds an OpenAPI 3.1 document for the routes in the `fusion-stack` middleware group, as one
 * version of the API sees them. It reads what the package already knows: JsonApiResource
 * fields typed from the model's casts and columns, ApiQuery includes, fieldsets, filters, sorts
 * and pagination, FormRequest rules, #[RequiresScope], #[Endpoint] and the error codes. For an
 * older version, routes it does not have are left out, frozen routes use their legacy action,
 * and every type, field and query parameter name passes through the version changes.
 */
final class Generator
{
    private const string JSON_API = ExceptionRenderer::CONTENT_TYPE;

    private const int EXAMPLE_SEED = 20260101;

    private const string EXAMPLE_TIME = '2026-01-01T12:00:00Z';

    private ?ApiVersion $version = null;

    /** @var array<string, array<string, mixed>> */
    private array $schemas = [];

    /** @var array<string, true> */
    private array $operationIds = [];

    /** @var array<string, string> Scopes the documented routes require, with their descriptions. */
    private array $scopes = [];

    /** @var array<string, string> Where each scope is first required. */
    private array $scopeLocations = [];

    /** @var array<string, array{kind: string, item: string, location: string}> */
    private array $undocumented = [];

    /** @var array<string, true> Schemas built with their model, so typed from its columns and casts. */
    private array $typed = [];

    public function __construct(
        private readonly Router $router,
        private readonly Container $container,
        private readonly Repository $config,
    ) {}

    /**
     * @param  ?ApiVersion  $version  Null while versioning is off.
     * @return array<string, mixed>
     */
    public function generate(?ApiVersion $version): array
    {
        $this->version = $version;
        $this->schemas = [];
        $this->operationIds = [];
        $this->typed = [];
        $this->scopes = [];
        $this->scopeLocations = [];
        $this->undocumented = [];
        $paths = [];

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            if (! in_array('fusion-stack', $route->gatherMiddleware(), true)) {
                continue;
            }

            $request = $this->request($route);

            if ($version !== null && ! $this->container->make(VersionResolver::class)->routeExists($route->getName(), $version)) {
                continue;
            }

            $action = $this->action($route, $request);
            $endpoint = $this->endpoint($route, $request);

            if ($endpoint?->hidden === true) {
                continue;
            }

            $path = '/'.ltrim(str_replace('?}', '}', $route->uri()), '/');

            if ($endpoint?->summary === null) {
                foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                    $this->missing('endpoint', "{$method} {$path}", $this->location($action));
                }
            }

            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $paths[$path][strtolower($method)] = $this->operation($route, $request, $method, $path, $action, $endpoint);
            }
        }

        foreach ($this->scopes as $scope => $description) {
            if ($description === '') {
                $this->missing('scope', $scope, $this->scopeLocations[$scope] ?? '');
            }
        }

        ksort($paths);
        ksort($this->schemas);

        return [
            'openapi' => '3.1.0',
            'info' => $this->info(),
            'servers' => $this->config->get('api.openapi.servers') ?? [['url' => $this->config->get('app.url', 'http://localhost')]],
            'paths' => $paths === [] ? new \stdClass : $paths,
            'components' => array_filter([
                'schemas' => [...$this->errorSchemas(), ...$this->schemas],
                'responses' => ['Error' => [
                    'description' => 'An error, in the JSON:API error format.',
                    'content' => [self::JSON_API => ['schema' => ['$ref' => '#/components/schemas/ErrorDocument']]],
                ]],
                'securitySchemes' => $this->config->get('api.auth.enabled') ? ['bearer' => [
                    'type' => 'http',
                    'scheme' => 'bearer',
                    'description' => 'An API key (`fs_live_…`) or a token from another configured guard.'.$this->scopeList(),
                ]] : null,
            ]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function info(): array
    {
        $title = $this->config->get('api.openapi.title') ?? $this->config->get('app.name', 'API');
        $info = array_filter([
            'title' => is_string($title) ? $title : 'API',
            'description' => $this->config->get('api.openapi.description'),
            'version' => $this->version === null ? $this->config->string('api.openapi.version', '1.0.0') : (string) $this->version,
        ], fn (mixed $value): bool => $value !== null);

        $deprecation = $this->version === null ? null : $this->container->make(VersionRegistry::class)->deprecation($this->version);

        if ($deprecation !== null) {
            $info['x-deprecated'] = true;

            if ($deprecation->sunset !== null) {
                $info['x-sunset'] = $deprecation->sunset->format('Y-m-d');
            }
        }

        return $info;
    }

    /**
     * @return array<string, mixed>
     */
    private function operation(Route $route, Request $request, string $method, string $path, ?ReflectionFunctionAbstract $action, ?Endpoint $endpoint): array
    {
        $query = null;
        $rules = [];
        $describes = [];
        $queryDescribes = [];
        $queryClass = '';
        $formClass = '';

        foreach ($action?->getParameters() ?? [] as $parameter) {
            $class = self::className($parameter->getType());

            if ($class !== null && is_subclass_of($class, ApiQuery::class)) {
                $instance = $this->container->make($class, ['request' => $request]);
                $query = $instance instanceof ApiQuery ? $instance->describe() : null;
                $queryDescribes = $instance instanceof ApiQuery ? Describe::fieldsOf($instance) : [];
                $queryClass = $class;
            } elseif ($class !== null && is_subclass_of($class, FormRequest::class)) {
                [$rules, $describes] = $this->rules($class, $request);
                $formClass = $class;
            }
        }

        [$resource, $collection] = $this->responseResource($action, $endpoint, $query);
        $model = $query['model'] ?? ($resource === null ? null : $this->modelFor($resource));
        $example = $this->exampleModel($model);
        $status = $endpoint->status ?? ($method === 'POST' && $resource !== null && ! $collection && $route->parameterNames() === [] ? 201 : 200);
        $required = $this->attributes($route, $request, RequiresScope::class);
        $scopes = array_map(fn (RequiresScope $scope): string => $scope->scope, $required);

        foreach ($required as $scope) {
            $this->scopeLocations[$scope->scope] ??= $this->location($action);
            $this->scopes[$scope->scope] = ($this->scopes[$scope->scope] ?? '') !== '' ? $this->scopes[$scope->scope] : $scope->description;
        }

        $scopeNotes = array_map(
            fn (RequiresScope $scope): string => "Requires the `{$scope->scope}` scope".($scope->description === '' ? '.' : ": {$scope->description}"),
            $required,
        );
        $description = implode("\n\n", array_filter([$endpoint?->description, ...$scopeNotes]));

        // A GET or HEAD request has no body, so its form request's rules are query parameters.
        $rulesInQuery = $rules !== [] && in_array($method, ['GET', 'HEAD'], true);

        $parameters = [
            ...array_map(fn (string $name): array => ['name' => $name, 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']], array_values(array_filter($route->parameterNames(), is_string(...)))),
            ...($query === null ? [] : $this->queryParameters($query, $request, $collection, $queryDescribes, $queryClass)),
            ...($rulesInQuery ? $this->ruleParameters($rules, $request, $describes, $formClass) : []),
            ...$this->headerParameters($method),
        ];

        $responses = [(string) $status => $this->successResponse($status, $resource, $model, $collection, $example, $request)];

        foreach ($this->errorStatuses($method, $route, $query !== null, $rules !== [], $scopes !== []) as $error) {
            $responses[(string) $error] = ['$ref' => '#/components/responses/Error'];
        }

        return array_filter([
            'operationId' => $this->operationId($route, $method, $path),
            'summary' => $endpoint->summary ?? Str::of($method.' '.$path)->toString(),
            'description' => $description === '' ? null : $description,
            'tags' => $endpoint !== null && $endpoint->tags !== [] ? $endpoint->tags : $this->tags($path),
            'parameters' => $parameters === [] ? null : $parameters,
            'requestBody' => $rules === [] || $rulesInQuery ? null : $this->requestBody($rules, $request, $example, $describes, $formClass),
            'responses' => $responses,
            'security' => $this->config->get('api.auth.enabled')
                ? ($scopes === [] ? [new \stdClass, ['bearer' => []]] : [['bearer' => array_values(array_unique($scopes))]])
                : null,
            'x-required-scopes' => $scopes === [] ? null : array_values(array_unique($scopes)),
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param  array<string, mixed>|null  $query
     * @return array{?class-string<JsonApiResource>, bool}
     */
    private function responseResource(?ReflectionFunctionAbstract $action, ?Endpoint $endpoint, ?array $query): array
    {
        $returns = self::className($action?->getReturnType());
        $resource = $endpoint?->resource;
        $collection = $returns !== null && is_a($returns, ResourceCollection::class, true);

        if ($resource === null && $returns !== null && is_subclass_of($returns, JsonApiResource::class)) {
            $resource = $returns;
        }

        if ($resource === null && $collection && is_string($query['model'] ?? null)) {
            $resource = $this->resourceFor($query['model']);
        }

        return [$resource !== null && is_a($resource, JsonApiResource::class, true) ? $resource : null, $collection];
    }

    /**
     * @param  ?class-string<JsonApiResource>  $resource
     * @return array<string, mixed>
     */
    private function successResponse(int $status, ?string $resource, mixed $model, bool $collection, ?Model $example, Request $request): array
    {
        if ($status === 204) {
            return ['description' => 'No content.'];
        }

        if ($resource === null) {
            return ['description' => 'Success.', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]];
        }

        $model = is_string($model) && is_subclass_of($model, Model::class) ? $model : null;
        $ref = $this->resourceSchema($resource, $model);
        $included = $this->includedRefs($resource, $model, $ref);
        $document = ['type' => 'object', 'required' => ['data'], 'properties' => [
            'data' => $collection ? ['type' => 'array', 'items' => ['$ref' => $ref]] : ['$ref' => $ref],
        ]];

        if ($included !== []) {
            $document['properties']['included'] = ['type' => 'array', 'items' => count($included) === 1 ? ['$ref' => $included[0]] : ['oneOf' => array_map(fn (string $ref): array => ['$ref' => $ref], $included)]];
        }

        if ($collection) {
            $link = ['type' => ['string', 'null'], 'format' => 'uri'];
            $document['properties']['links'] = ['type' => 'object', 'properties' => ['first' => $link, 'prev' => $link, 'next' => $link, 'last' => $link]];
            $document['properties']['meta'] = ['type' => 'object', 'properties' => ['page' => ['type' => 'object', 'properties' => [
                'size' => ['type' => 'integer'], 'number' => ['type' => 'integer'], 'total' => ['type' => 'integer'],
            ]]]];
        }

        $media = ['schema' => $document];

        if ($example !== null) {
            try {
                $response = $collection ? $resource::collection([$example])->response($request) : (new $resource($example))->response($request);
                $data = $response->getData(true);
                $media['example'] = is_array($data) ? $this->downgrade($data, $request) : null;
            } catch (Throwable) {
                // A resource that needs more than the model, such as a loaded relation, has no example.
            }
        }

        return ['description' => $collection ? 'A page of resources.' : 'The resource.', 'content' => [self::JSON_API => array_filter($media, fn (mixed $value): bool => $value !== null)]];
    }

    /**
     * Register the schema for a resource and return its reference.
     *
     * @param  class-string<JsonApiResource>  $resource
     * @param  ?class-string<Model>  $model
     */
    private function resourceSchema(string $resource, ?string $model): string
    {
        $type = $this->resourceType($resource, $model);
        $clientType = $this->clientName($type);
        $name = Str::studly(str_replace(['-', '.'], '_', $clientType)).'Resource';
        $ref = "#/components/schemas/{$name}";

        // A route that knows the model rebuilds a schema an earlier route built without it.
        if (isset($this->schemas[$name]) && ($model === null || isset($this->typed[$name]))) {
            return $ref;
        }

        $this->schemas[$name] = [];

        if ($model !== null) {
            $this->typed[$name] = true;
        }

        $instance = $model === null ? null : new $model;
        $describes = $this->resourceDescribes($resource);
        $attributes = $this->resourceList($resource, 'attributes', 'toAttributes');
        $relationships = $this->resourceList($resource, 'relationships', 'toRelationships');

        foreach ([$attributes ?? [], $relationships ?? []] as $fields) {
            foreach ($fields as $key => $value) {
                $field = is_int($key) ? (is_string($value) ? $value : null) : (string) $key;

                if ($field !== null && ! isset($describes[$field])) {
                    $this->missing('field', "{$type}.{$field}", $resource);
                }
            }
        }

        $attributeSchema = $attributes === null
            ? ['type' => 'object']
            : ['type' => 'object', 'properties' => $this->attributeProperties($type, array_map(fn (int|string $key, mixed $value): string => is_int($key) && is_string($value) ? $value : (string) $key, array_keys($attributes), $attributes), $instance, $describes)];

        $relationshipProperties = [];

        foreach ($relationships ?? [] as $key => $value) {
            $relation = is_int($key) ? (is_string($value) ? $value : null) : (string) $key;

            if ($relation === null) {
                continue;
            }

            [$relatedType, $toMany] = $this->relationshipTarget($instance, $relation, is_int($key) ? null : $value);
            $identifier = ['type' => 'object', 'required' => ['type', 'id'], 'properties' => [
                'type' => $relatedType === null ? ['type' => 'string'] : ['type' => 'string', 'const' => $this->clientName($relatedType)],
                'id' => ['type' => 'string'],
            ]];
            $property = ['type' => 'object', 'properties' => ['data' => match ($toMany) {
                true => ['type' => 'array', 'items' => $identifier],
                false => ['oneOf' => [$identifier, ['type' => 'null']]],
                null => [],
            }]];
            $relationshipProperties[$this->clientName($type, $relation)] = isset($describes[$relation]) ? $describes[$relation]->apply($property) : $property;
        }

        $this->schemas[$name] = ['type' => 'object', 'required' => ['type', 'id'], 'properties' => array_filter([
            'type' => ['type' => 'string', 'const' => $clientType],
            'id' => ['type' => 'string'],
            'attributes' => $attributeSchema,
            'relationships' => $relationships === null ? ['type' => 'object'] : ($relationshipProperties === [] ? null : ['type' => 'object', 'properties' => $relationshipProperties]),
            'links' => ['type' => 'object'],
            'meta' => ['type' => 'object'],
        ])];

        return $ref;
    }

    /**
     * References to the resources a document can include: those reachable through relationships.
     *
     * @param  class-string<JsonApiResource>  $resource
     * @param  ?class-string<Model>  $model
     * @param  array<string, true>  $seen
     * @return list<string>
     */
    private function includedRefs(string $resource, ?string $model, string $self, array &$seen = []): array
    {
        $key = $resource.'|'.$model;

        if (isset($seen[$key])) {
            return [];
        }

        $seen[$key] = true;
        $refs = [];
        $instance = $model === null ? null : new $model;

        foreach ($this->resourceList($resource, 'relationships', 'toRelationships') ?? [] as $relationKey => $value) {
            $relation = is_int($relationKey) ? (is_string($value) ? $value : null) : (string) $relationKey;
            $related = $relation === null || $instance === null ? null : $this->relation($instance, $relation)?->getRelated();
            $relatedResource = ! is_int($relationKey) && is_string($value) && is_subclass_of($value, JsonApiResource::class)
                ? $value
                : ($related === null ? null : $this->resourceFor($related::class));

            if ($relatedResource === null) {
                continue;
            }

            $relatedModel = $related === null ? null : $related::class;
            $refs[] = $this->resourceSchema($relatedResource, $relatedModel);
            array_push($refs, ...$this->includedRefs($relatedResource, $relatedModel, $self, $seen));
        }

        $refs = array_values(array_unique($refs));
        sort($refs);

        return $refs;
    }

    /**
     * @param  list<string>  $attributes
     * @param  array<string, Describe>  $describes
     * @return array<array-key, array<array-key, mixed>|\stdClass>
     */
    private function attributeProperties(string $type, array $attributes, ?Model $model, array $describes): array
    {
        $columns = [];

        if ($model !== null) {
            try {
                foreach ($model->getConnection()->getSchemaBuilder()->getColumns($model->getTable()) as $column) {
                    $columns[$column['name']] = $column;
                }
            } catch (Throwable) {
                // Without a database the attributes stay untyped.
            }
        }

        $casts = $model?->getCasts() ?? [];
        $properties = [];

        foreach ($attributes as $attribute) {
            $schema = self::castSchema($casts[$attribute] ?? null)
                ?? (in_array($attribute, [$model?->getCreatedAtColumn(), $model?->getUpdatedAtColumn()], true) ? ['type' => 'string', 'format' => 'date-time'] : null)
                ?? self::columnSchema($columns[$attribute]['type_name'] ?? null)
                ?? [];

            if (($columns[$attribute]['nullable'] ?? false) === true && isset($schema['type']) && is_string($schema['type'])) {
                $schema['type'] = [$schema['type'], 'null'];
            }

            if (isset($describes[$attribute])) {
                $schema = $describes[$attribute]->apply($schema);

                // Only attributes: request bodies are nullable by their rules, and a relationship's data says so itself.
                if ($describes[$attribute]->nullable && is_string($schema['type'] ?? null)) {
                    $schema['type'] = [$schema['type'], 'null'];
                }
            }

            $properties[$this->clientName($type, $attribute)] = $schema === [] ? new \stdClass : $schema;
        }

        return $properties;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function castSchema(mixed $cast): ?array
    {
        if (! is_string($cast)) {
            return null;
        }

        if (enum_exists($cast) && is_subclass_of($cast, BackedEnum::class)) {
            $values = array_map(fn (BackedEnum $case): int|string => $case->value, $cast::cases());

            return ['type' => is_int($values[0] ?? '') ? 'integer' : 'string', 'enum' => $values];
        }

        return match (Str::before(strtolower($cast), ':')) {
            'int', 'integer', 'timestamp' => ['type' => 'integer'],
            'real', 'float', 'double', 'decimal' => ['type' => 'number'],
            'bool', 'boolean' => ['type' => 'boolean'],
            'string', 'encrypted', 'hashed' => ['type' => 'string'],
            'date', 'datetime', 'immutable_date', 'immutable_datetime' => ['type' => 'string', 'format' => 'date-time'],
            // An array or object stored as text: untyped rather than typed from the column, so a
            // #[Describe] example can type it.
            'array', 'json', 'object', 'collection' => [],
            default => null,
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function columnSchema(mixed $type): ?array
    {
        if (! is_string($type)) {
            return null;
        }

        $type = strtolower($type);

        return match (true) {
            str_contains($type, 'int') => ['type' => 'integer'],
            in_array($type, ['bool', 'boolean'], true) => ['type' => 'boolean'],
            in_array($type, ['real', 'float', 'double', 'decimal', 'numeric'], true) => ['type' => 'number'],
            in_array($type, ['date', 'datetime', 'timestamp', 'timestamptz'], true) => ['type' => 'string', 'format' => 'date-time'],
            str_contains($type, 'char') || str_contains($type, 'text') || $type === 'uuid' => ['type' => 'string'],
            default => null,
        };
    }

    /**
     * The related type and whether the relationship is to-many; nulls when unknown.
     *
     * @return array{?string, ?bool}
     */
    private function relationshipTarget(?Model $model, string $relation, mixed $resource): array
    {
        $related = $model === null ? null : $this->relation($model, $relation);

        if ($related === null) {
            return [is_string($resource) && is_subclass_of($resource, JsonApiResource::class) ? $this->resourceType($resource, null) : null, null];
        }

        $toOne = $related instanceof BelongsTo || $related instanceof HasOne || $related instanceof MorphOne || $related instanceof HasOneThrough;
        $relatedModel = $related->getRelated();
        $relatedResource = is_string($resource) && is_subclass_of($resource, JsonApiResource::class) ? $resource : $this->resourceFor($relatedModel::class);

        return [$relatedResource === null ? self::modelType($relatedModel) : $this->resourceType($relatedResource, $relatedModel::class), ! $toOne];
    }

    /**
     * @return Relation<Model, Model, mixed>|null
     */
    private function relation(Model $model, string $name): ?Relation
    {
        if (! method_exists($model, $name)) {
            return null;
        }

        try {
            $relation = $model->{$name}();
        } catch (Throwable) {
            return null;
        }

        /** @var Relation<Model, Model, mixed>|null */
        return $relation instanceof Relation ? $relation : null;
    }

    /**
     * The resource's attribute or relationship list, or null when a method computes it.
     *
     * @param  class-string<JsonApiResource>  $resource
     * @return array<array-key, mixed>|null
     */
    private function resourceList(string $resource, string $property, string $method): ?array
    {
        $class = new ReflectionClass($resource);

        if ($class->getMethod($method)->getDeclaringClass()->getName() !== JsonApiResource::class) {
            return null;
        }

        $value = $class->getDefaultProperties()[$property] ?? [];

        return is_array($value) ? $value : [];
    }

    /**
     * @param  class-string<JsonApiResource>  $resource
     * @param  ?class-string<Model>  $model
     */
    private function resourceType(string $resource, ?string $model): string
    {
        try {
            $type = (new $resource(null))->toType(new Request);
        } catch (Throwable) {
            $type = null;
        }

        if (is_string($type)) {
            return $type;
        }

        if ($resource === JsonApiResource::class && $model !== null) {
            return self::modelType(new $model);
        }

        return Str::of(class_basename($resource))->basename('Resource')->snake()->pluralStudly()->toString();
    }

    private static function modelType(Model $model): string
    {
        $alias = Relation::getMorphAlias($model::class);

        return Str::of($alias !== $model::class ? (string) $alias : class_basename($model))->snake()->pluralStudly()->toString();
    }

    /**
     * The JsonApiResource for a model: its #[UseResource], or Laravel's naming convention.
     *
     * @return ?class-string<JsonApiResource>
     */
    private function resourceFor(string $model): ?string
    {
        if (! class_exists($model)) {
            return null;
        }

        $attribute = (new ReflectionClass($model))->getAttributes(UseResource::class)[0] ?? null;
        $candidates = $attribute !== null ? [$attribute->newInstance()->class] : (method_exists($model, 'guessResourceName') ? (array) $model::guessResourceName() : []);

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && is_subclass_of($candidate, JsonApiResource::class)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $query  From ApiQuery::describe().
     * @param  array<string, Describe>  $describes  The query's #[Describe] attributes, by filter.
     * @return list<array<string, mixed>>
     */
    private function queryParameters(array $query, Request $request, bool $collection, array $describes, string $queryClass): array
    {
        /** @var array{model: class-string<Model>, type: string, includes: list<string>, fields: array<string, list<string>>, filters: array<string, list<string>>, sorts: list<string>, default_sort: string, pagination: string, with_total: bool} $query */
        $type = $query['type'];
        $parameters = [];
        $list = fn (array $values): string => implode(', ', array_filter($values, is_string(...)));

        if ($query['includes'] !== []) {
            $includes = array_map(fn (string $path): string => $this->clientPath($query['model'], $type, $path, $request), $query['includes']);
            $parameters[] = $this->queryParameter('include', 'Related resources to include, comma-separated. Allowed: '.$list($includes).'. Nested paths include their parents.', self::withParents($includes));
        }

        foreach ($query['fields'] as $fieldsType => $fields) {
            $clientType = $this->clientName($fieldsType, null, $request);
            $names = array_map(fn (string $field): string => $this->clientName($fieldsType, $field, $request), $fields);
            $parameters[] = $this->queryParameter("fields[{$clientType}]", "Only these fields of {$clientType}, comma-separated: ".$list($names).'.', $names);
        }

        if ($collection) {
            foreach ($query['filters'] as $name => $operators) {
                $clientName = $this->clientName($type, $name, $request);
                $described = $describes[$name]->description ?? null;

                if ($described === null) {
                    $this->missing('filter', "{$type}.{$name}", $queryClass);
                }

                foreach ($operators as $operator) {
                    $parameters[] = $this->queryParameter(
                        $operator === 'eq' ? "filter[{$clientName}]" : "filter[{$clientName}][{$operator}]",
                        match ($operator) {
                            'eq' => "Only results whose {$clientName} matches.",
                            'in' => "Only results whose {$clientName} is one of these comma-separated values.",
                            default => "Only results whose {$clientName} is {$operator} the value.",
                        }.($described === null ? '' : " {$described}"),
                        $operator === 'in' ? [] : null,
                    );
                }
            }

            if ($query['sorts'] !== []) {
                $sorts = array_map(fn (string $sort): string => $this->clientName($type, $sort, $request), $query['sorts']);
                $default = $query['default_sort'] === '' ? 'by ID' : 'by '.$query['default_sort'];
                $parameters[] = $this->queryParameter('sort', 'Comma-separated fields, `-` for descending. Allowed: '.$list($sorts).". Defaults to {$default}.", [...$sorts, ...array_map(fn (string $sort): string => "-{$sort}", $sorts)]);
            }

            $max = $this->config->get('api.query.max_page_size', 100);
            $parameters[] = ['name' => 'page[size]', 'in' => 'query', 'description' => 'Results per page.', 'schema' => [
                'type' => 'integer', 'minimum' => 1, 'maximum' => is_int($max) ? $max : 100, 'default' => $this->config->get('api.query.page_size', 25),
            ]];

            if ($query['pagination'] === 'offset') {
                $parameters[] = ['name' => 'page[number]', 'in' => 'query', 'description' => 'The page, from 1.', 'schema' => ['type' => 'integer', 'minimum' => 1, 'default' => 1]];
            } else {
                $parameters[] = $this->queryParameter('page[after]', 'A cursor from `links.next`.');
                $parameters[] = $this->queryParameter('page[before]', 'A cursor from `links.prev`.');
            }
        }

        return $parameters;
    }

    /**
     * Include paths and their parents, which are allowed too: `customer.orders` adds `customer`.
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    private static function withParents(array $paths): array
    {
        $all = [];

        foreach ($paths as $path) {
            $segments = explode('.', $path);

            foreach (array_keys($segments) as $i) {
                $all[] = implode('.', array_slice($segments, 0, $i + 1));
            }
        }

        return array_values(array_unique($all));
    }

    /**
     * A query parameter. With $values it is a comma-separated list, described the standard way
     * (an array in form style, not exploded) so generators can type it; an empty $values allows
     * any items.
     *
     * @param  list<string>|null  $values
     * @return array<string, mixed>
     */
    private function queryParameter(string $name, string $description, ?array $values = null): array
    {
        if ($values === null) {
            return ['name' => $name, 'in' => 'query', 'description' => $description, 'schema' => ['type' => 'string']];
        }

        $items = $values === [] ? ['type' => 'string'] : ['type' => 'string', 'enum' => $values];

        return ['name' => $name, 'in' => 'query', 'description' => $description, 'style' => 'form', 'explode' => false, 'schema' => ['type' => 'array', 'items' => $items]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function headerParameters(string $method): array
    {
        $parameters = [];

        if ($this->version !== null) {
            $parameters[] = ['name' => VersionResolver::HEADER, 'in' => 'header', 'description' => 'The API version. Without it, requests get the version the API key is pinned to, or the default version.', 'schema' => ['type' => 'string', 'example' => (string) $this->version]];
        }

        /** @var list<string> $methods */
        $methods = $this->config->get('api.idempotency.methods', ['POST', 'PATCH', 'DELETE']);

        if ($this->config->get('api.idempotency.enabled') && in_array($method, $methods, true)) {
            $parameters[] = ['name' => 'Idempotency-Key', 'in' => 'header', 'description' => 'A unique value, such as a UUID, to retry the request safely.', 'schema' => ['type' => 'string', 'maxLength' => 255]];
        }

        return $parameters;
    }

    /**
     * @return list<int>
     */
    private function errorStatuses(string $method, Route $route, bool $query, bool $body, bool $scopes): array
    {
        /** @var list<string> $idempotent */
        $idempotent = $this->config->get('api.idempotency.methods', ['POST', 'PATCH', 'DELETE']);

        return array_keys(array_filter([
            400 => $query || $this->version !== null,
            401 => $scopes,
            403 => $scopes,
            404 => $route->parameterNames() !== [],
            409 => $this->config->get('api.idempotency.enabled') && in_array($method, $idempotent, true),
            410 => $this->version !== null,
            422 => $body,
            429 => (bool) $this->config->get('api.rate_limit.enabled'),
        ]));
    }

    /**
     * A GET endpoint's form request rules as query parameters: `q` for a field, `filter[status]` for
     * a nested one. A field whose rules include `array` is a comma-separated list, as ApiRequest
     * splits it, typed from its `field.*` rules.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<string, Describe>  $describes
     * @return list<array<string, mixed>>
     */
    private function ruleParameters(array $rules, Request $request, array $describes, string $formClass): array
    {
        $schema = RuleSchema::from($rules);
        $parameters = [];

        foreach ($rules as $field => $fieldRules) {
            $segments = explode('.', $field);

            if (in_array('*', $segments, true)) {
                continue;
            }

            $describe = $describes[$field] ?? null;

            if ($describe === null) {
                $this->missing('field', $field, $formClass);
            }

            $property = $schema;
            $required = false;

            foreach ($segments as $segment) {
                $names = $property['required'] ?? [];
                $required = is_array($names) && in_array($segment, $names, true);
                $children = $property['properties'] ?? [];
                $child = is_array($children) ? $children[$segment] ?? [] : [];
                $property = is_array($child) ? $child : [];
            }

            // A parent of nested fields (`filter` for `filter.status`) is not a parameter itself.
            if (($property['type'] ?? null) === 'object') {
                continue;
            }

            $segments[0] = $this->clientName('', $segments[0], $request);
            $name = array_shift($segments).implode('', array_map(fn (string $segment): string => "[{$segment}]", $segments));
            $parameter = array_filter([
                'name' => $name,
                'in' => 'query',
                'description' => $describe?->description,
                'required' => $required ?: null,
            ], fn (mixed $value): bool => $value !== null);

            if (in_array('array', (array) ($property['type'] ?? []), true)) {
                $parameter += ['style' => 'form', 'explode' => false];
            }

            $property = $describe === null ? $property : $describe->apply($property);
            unset($property['description']);
            $parameter['schema'] = $property === [] ? new \stdClass : $property;
            $parameters[] = $parameter;
        }

        return $parameters;
    }

    /**
     * @param  array<string, mixed>  $rules
     * @param  array<string, Describe>  $describes
     * @return array<string, mixed>
     */
    private function requestBody(array $rules, Request $request, ?Model $example, array $describes, string $formClass): array
    {
        $jsonApi = array_any(array_keys($rules), fn (string $field): bool => str_starts_with($field, 'data.'));
        $type = '';

        $typeRule = $rules['data.type'] ?? null;
        $typeRule = is_array($typeRule) ? implode('|', array_filter($typeRule, is_string(...))) : $typeRule;

        if ($jsonApi && is_string($typeRule) && preg_match('/(?:^|\|)in:([^|,]+)/', $typeRule, $match) === 1) {
            $type = $match[1];
        }

        $renamed = [];
        $described = [];

        foreach ($rules as $field => $fieldRules) {
            $segments = explode('.', $field);
            $original = $segments;
            $name = $jsonApi
                ? (in_array($original[1] ?? null, ['attributes', 'relationships'], true) ? ($original[2] ?? null) : null)
                : $original[0];

            if ($name !== null && $name !== '*' && ! isset($describes[$name]) && ! isset($describes[$field])) {
                $this->missing('field', $type === '' ? $name : "{$type}.{$name}", $formClass);
            }

            if ($jsonApi && in_array($segments[1] ?? null, ['attributes', 'relationships'], true) && isset($segments[2])) {
                $segments[2] = $this->clientName($type, $segments[2], $request);
            } elseif (! $jsonApi) {
                $segments[0] = $this->clientName($type, $segments[0], $request);
            }

            $renamed[implode('.', $segments)] = $field === 'data.type' && $type !== ''
                ? 'required|in:'.$this->clientName($type, null, $request)
                : $fieldRules;

            // A rule key, or a JSON:API attribute or relationship by its name alone.
            if (isset($describes[$field])) {
                $described[implode('.', $segments)] = $describes[$field];
            } elseif ($jsonApi && in_array($original[1] ?? null, ['attributes', 'relationships'], true) && isset($original[2], $describes[$original[2]])) {
                $described[implode('.', array_slice($segments, 0, 3))] = $describes[$original[2]];
            }
        }

        $schema = RuleSchema::from($renamed);

        foreach ($described as $path => $describe) {
            $schema = self::describeAt($schema, explode('.', $path), $describe);
        }

        return ['required' => true, 'content' => [($jsonApi ? self::JSON_API : 'application/json') => [
            'schema' => $schema,
            'example' => $this->downgrade($this->bodyExample($rules, $jsonApi, $example, $describes), $request),
        ]]];
    }

    /**
     * A request body in the latest version's names: attribute values from the example model when
     * it has them, others from the rules.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<string, Describe>  $describes
     * @return array<array-key, mixed>
     */
    private function bodyExample(array $rules, bool $jsonApi, ?Model $example, array $describes): array
    {
        $values = $example?->attributesToArray() ?? [];
        $body = [];

        foreach ($rules as $field => $fieldRules) {
            $segments = explode('.', $field);
            $isParent = array_any(array_keys($rules), fn (string $other): bool => str_starts_with($other, $field.'.'));

            if (in_array('*', $segments, true) || $isParent) {
                continue;
            }

            $attribute = $jsonApi ? (($segments[1] ?? null) === 'attributes' && count($segments) === 3 ? $segments[2] : null) : (count($segments) === 1 ? $segments[0] : null);
            $describe = $describes[$field] ?? ($attribute === null ? null : $describes[$attribute] ?? null);
            $value = match (true) {
                $describe?->example !== null => $describe->example,
                $attribute !== null && array_key_exists($attribute, $values) && $values[$attribute] !== null => $values[$attribute],
                $describe !== null && $describe->values !== [] => array_key_first($describe->values),
                default => RuleSchema::example($fieldRules),
            };

            data_set($body, $field, $value);
        }

        /** @var array<array-key, mixed> $body */
        return $body;
    }

    /**
     * The form request's rules and the fields it describes.
     *
     * @param  class-string<FormRequest>  $class
     * @return array{array<string, mixed>, array<string, Describe>}
     */
    private function rules(string $class, Request $request): array
    {
        try {
            $form = $class::createFrom($request);
            $form->setContainer($this->container);
            $rules = method_exists($form, 'rules') ? $this->container->call($form->rules(...)) : [];
            $describes = Describe::fieldsOf($form);
        } catch (Throwable) {
            return [[], []];
        }

        /** @var array<string, mixed> $rules */
        $rules = is_array($rules) ? array_filter($rules, fn (mixed $value, int|string $key): bool => is_string($key), ARRAY_FILTER_USE_BOTH) : [];

        return [$rules, $describes];
    }

    /**
     * Apply a field's description to the property at a dot path of a body schema.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  list<string>  $path
     * @return array<array-key, mixed>
     */
    private static function describeAt(array $schema, array $path, Describe $describe): array
    {
        $segment = array_shift($path);

        if ($segment === null) {
            return $describe->apply($schema);
        }

        $key = $segment === '*' ? 'items' : 'properties';
        $children = $segment === '*' ? ['*' => $schema['items'] ?? null] : $schema['properties'] ?? null;

        if (! is_array($children) || ! isset($children[$segment])) {
            return $schema;
        }

        $child = $children[$segment];
        $child = self::describeAt(is_array($child) ? $child : [], $path, $describe);

        if ($segment === '*') {
            $schema['items'] = $child;
        } else {
            $children[$segment] = $child;
            $schema[$key] = $children;
        }

        return $schema;
    }

    /**
     * The fields a resource describes.
     *
     * @param  class-string<JsonApiResource>  $resource
     * @return array<string, Describe>
     */
    private function resourceDescribes(string $resource): array
    {
        try {
            return Describe::fieldsOf(new $resource(null));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Pass a latest-version document or body through the version's changes, as a response would.
     *
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed>
     */
    private function downgrade(array $document, Request $request): array
    {
        if ($this->version === null) {
            return $document;
        }

        return $this->container->make(Transformer::class)->transformResponse($document, new ResponseContext($request, $this->version, 200));
    }

    /**
     * An unsaved model from the model's factory, without creating parent models. Faker and
     * Str::random are seeded while it is made, so the same document is generated every time.
     */
    private function exampleModel(mixed $model): ?Model
    {
        if (! is_string($model) || ! is_subclass_of($model, Model::class) || ! method_exists($model, 'factory')) {
            return null;
        }

        $faker = class_exists(FakerGenerator::class) ? $this->container->make(FakerGenerator::class, ['locale' => $this->config->get('app.faker_locale', 'en_US')]) : null;
        $faker?->seed(self::EXAMPLE_SEED);

        if ($faker !== null) {
            Str::createRandomStringsUsing(fn (int $length): string => $faker->regexify("[A-Za-z0-9]{{$length}}"));
        }

        try {
            /** @var callable(): mixed $make */
            $make = [$model, 'factory'];
            $factory = $make();
            $instance = $factory instanceof Factory ? $factory->withoutParents()->make() : null;
        } catch (Throwable) {
            $instance = null;
        } finally {
            $faker?->seed();
            Str::createRandomStringsNormally();
        }

        if (! $instance instanceof Model) {
            return null;
        }

        if ($instance->getKey() === null && $instance->getIncrementing()) {
            $instance->setAttribute($instance->getKeyName(), 1);
        }

        if ($instance->usesTimestamps()) {
            foreach ([$instance->getCreatedAtColumn(), $instance->getUpdatedAtColumn()] as $column) {
                if ($column !== null && $instance->getAttribute($column) === null) {
                    $instance->setAttribute($column, Date::parse(self::EXAMPLE_TIME));
                }
            }
        }

        return $instance;
    }

    /**
     * The model a resource presents: the morph map's model for its type, or the model Laravel's
     * naming convention pairs with it (App\\Http\\Resources\\OrderResource for App\\Models\\Order).
     *
     * @param  class-string<JsonApiResource>  $resource
     * @return ?class-string<Model>
     */
    private function modelFor(string $resource): ?string
    {
        $morphed = Relation::getMorphedModel($this->resourceType($resource, null));

        if (is_string($morphed) && is_subclass_of($morphed, Model::class)) {
            return $morphed;
        }

        $guess = Str::replaceLast('Resource', '', str_replace('\\Http\\Resources\\', '\\Models\\', $resource));

        return class_exists($guess) && is_subclass_of($guess, Model::class) && $this->resourceFor($guess) === $resource ? $guess : null;
    }

    /**
     * The name the version uses for a type or one of its fields. The request carries the route, for
     * changes scoped to route names, and any legacy action, whose changes stop at the freeze.
     */
    private function clientName(string $type, ?string $field = null, ?Request $request = null): string
    {
        if ($this->version === null) {
            return $field ?? $type;
        }

        $request ??= new Request;
        $request->attributes->set(ApiVersion::class, $this->version);
        [$type, $field] = $this->container->make(Transformer::class)->downgradeName(new ResponseContext($request, $this->version, 200), $type, $field);

        return $field ?? $type;
    }

    /**
     * An include path in the version's names, following the model's relationships.
     *
     * @param  class-string<Model>  $model
     */
    private function clientPath(string $model, string $type, string $path, Request $request): string
    {
        $current = new $model;
        $segments = [];

        foreach (explode('.', $path) as $segment) {
            $segments[] = $this->clientName($type, $segment, $request);
            $related = $current === null ? null : $this->relation($current, $segment)?->getRelated();
            $current = $related;
            $type = $related === null ? $type : (($resource = $this->resourceFor($related::class)) !== null ? $this->resourceType($resource, $related::class) : self::modelType($related));
        }

        return implode('.', $segments);
    }

    private function request(Route $route): Request
    {
        $request = Request::create('/'.ltrim($route->uri(), '/'));
        $request->setRouteResolver(fn (): Route => $route);

        if ($this->version !== null) {
            $request->attributes->set(ApiVersion::class, $this->version);
            $legacy = $this->container->make(VersionResolver::class)->legacyAction($request, $this->version);

            if ($legacy !== null) {
                $request->attributes->set(LegacyAction::class, $legacy);
            }
        }

        return $request;
    }

    private function action(Route $route, Request $request): ?ReflectionFunctionAbstract
    {
        $legacy = $request->attributes->get(LegacyAction::class);

        if ($legacy instanceof LegacyAction) {
            return new ReflectionMethod($legacy->controller, $legacy->method);
        }

        $uses = $route->getAction('uses');

        if ($uses instanceof Closure) {
            return new ReflectionFunction($uses);
        }

        $controller = $route->getControllerClass();
        $method = $route->getActionMethod();

        return $controller !== null && method_exists($controller, $method) ? new ReflectionMethod($controller, $method) : null;
    }

    private function endpoint(Route $route, Request $request): ?Endpoint
    {
        $endpoint = $this->attributes($route, $request, Endpoint::class)[0] ?? null;
        $uses = $route->getAction('uses');

        // A closure route carries #[Endpoint] on the closure.
        if ($endpoint === null && $uses instanceof Closure && ! $request->attributes->get(LegacyAction::class) instanceof LegacyAction) {
            $endpoint = ((new ReflectionFunction($uses))->getAttributes(Endpoint::class)[0] ?? null)?->newInstance();
        }

        return $endpoint;
    }

    /**
     * Attributes on the action that serves the version: the legacy action when there is one.
     *
     * @template T of object
     *
     * @param  class-string<T>  $attribute
     * @return list<T>
     */
    private function attributes(Route $route, Request $request, string $attribute): array
    {
        $legacy = $request->attributes->get(LegacyAction::class);

        if (! $legacy instanceof LegacyAction) {
            return RouteAttributes::of($route, $attribute);
        }

        return RouteAttributes::ofAction($legacy->controller, $legacy->method, $attribute);
    }

    private function operationId(Route $route, string $method, string $path): string
    {
        $base = $route->getName() ?? Str::camel(strtolower($method).' '.preg_replace('/[^A-Za-z0-9]+/', ' ', $path));
        $id = $base;

        for ($i = 2; isset($this->operationIds[$id]); $i++) {
            $id = Str::camel(strtolower($method).' '.$base);
            $id = isset($this->operationIds[$id]) ? "{$base}{$i}" : $id;
        }

        $this->operationIds[$id] = true;

        return $id;
    }

    /**
     * @return list<string>
     */
    private function tags(string $path): array
    {
        foreach (explode('/', trim($path, '/')) as $segment) {
            if ($segment !== '' && ! str_starts_with($segment, '{') && preg_match('/\Av\d+\z/', $segment) !== 1) {
                return [$segment];
            }
        }

        return [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function errorSchemas(): array
    {
        /** @var list<string> $own */
        $own = $this->config->get('api.openapi.error_codes', []);
        $enums = [ApiErrorCode::class, ...$own];
        $descriptions = [];

        foreach ($enums as $enum) {
            if (! enum_exists($enum) || ! is_subclass_of($enum, BackedEnum::class)) {
                continue;
            }

            foreach ($enum::cases() as $case) {
                // Each code once; an application's own case replaces the package's.
                $described = Description::of($case);
                $text = $described ?? ($case instanceof ErrorCode ? $case->title().'.' : '');
                $key = 'error code|'.$case->value;
                unset($this->undocumented[$key]);

                if ($described === null) {
                    $this->undocumented[$key] = ['kind' => 'error code', 'item' => (string) $case->value, 'location' => $enum];
                }

                $descriptions[(string) $case->value] = trim(($case instanceof ErrorCode ? $case->status().': ' : '').$text, ': ');
            }
        }

        ksort($descriptions);
        $codes = array_map(strval(...), array_keys($descriptions));

        return [
            'Error' => ['type' => 'object', 'required' => ['status', 'code', 'title'], 'properties' => [
                'status' => ['type' => 'string', 'description' => 'The HTTP status code.'],
                'code' => ['type' => 'string', 'enum' => $codes, 'description' => 'A stable, machine-readable error code.', 'x-enumDescriptions' => $descriptions],
                'title' => ['type' => 'string'],
                'detail' => ['type' => 'string'],
                'source' => ['type' => 'object', 'properties' => [
                    'pointer' => ['type' => 'string', 'description' => 'A JSON pointer to the request document member at fault.'],
                    'parameter' => ['type' => 'string', 'description' => 'The query parameter at fault.'],
                    'header' => ['type' => 'string', 'description' => 'The request header at fault.'],
                ]],
                'links' => ['type' => 'object'],
                'meta' => ['type' => 'object', 'properties' => ['request_id' => ['type' => 'string']]],
            ]],
            'ErrorDocument' => ['type' => 'object', 'required' => ['errors'], 'properties' => [
                'errors' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Error']],
            ]],
        ];
    }

    /**
     * What the last generated document has no description for: endpoints without an #[Endpoint]
     * summary, resource and request body fields, filters, error codes and scopes. Types, fields
     * and filters are named as in the code. api:docs:lint reports them.
     *
     * @return list<array{kind: string, item: string, location: string}>
     */
    public function undocumented(): array
    {
        $gaps = array_values($this->undocumented);
        usort($gaps, fn (array $a, array $b): int => [$a['kind'], $a['item'], $a['location']] <=> [$b['kind'], $b['item'], $b['location']]);

        return $gaps;
    }

    private function missing(string $kind, string $item, string $location): void
    {
        $this->undocumented["{$kind}|{$item}|{$location}"] = ['kind' => $kind, 'item' => $item, 'location' => $location];
    }

    /**
     * Where an action is defined, such as `App\Http\Controllers\OrderController@index` or
     * `routes/api.php:12` for a closure.
     */
    private function location(?ReflectionFunctionAbstract $action): string
    {
        if ($action instanceof ReflectionMethod) {
            return $action->class.'@'.$action->name;
        }

        $file = $action?->getFileName();
        $cwd = getcwd();

        if ($action === null || ! is_string($file)) {
            return '';
        }

        return (is_string($cwd) ? Str::after($file, $cwd.DIRECTORY_SEPARATOR) : $file).':'.$action->getStartLine();
    }

    /**
     * The scopes the documented routes require, as a Markdown list for the security scheme.
     */
    private function scopeList(): string
    {
        if ($this->scopes === []) {
            return '';
        }

        ksort($this->scopes);
        $lines = array_map(
            fn (string $scope, string $description): string => "- `{$scope}`".($description === '' ? '' : ": {$description}"),
            array_keys($this->scopes),
            $this->scopes,
        );

        return "\n\nScopes:\n\n".implode("\n", $lines);
    }

    /**
     * @return ?class-string
     */
    private static function className(mixed $type): ?string
    {
        return $type instanceof ReflectionNamedType && ! $type->isBuiltin() && class_exists($type->getName()) ? $type->getName() : null;
    }
}
