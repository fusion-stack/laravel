<?php

use FusionStack\Laravel\Auth\RequiresScope;
use FusionStack\Laravel\Errors\ApiErrorCode;
use FusionStack\Laravel\Errors\ErrorCode;
use FusionStack\Laravel\Http\ApiRequest;
use FusionStack\Laravel\OpenApi\Describe;
use FusionStack\Laravel\OpenApi\Description;
use FusionStack\Laravel\OpenApi\Endpoint;
use FusionStack\Laravel\OpenApi\Generator;
use FusionStack\Laravel\OpenApi\RuleSchema;
use FusionStack\Laravel\Tests\Fixtures\Query\Customer;
use FusionStack\Laravel\Tests\Fixtures\Query\Order;
use FusionStack\Laravel\Tests\Fixtures\Query\OrderQuery;
use FusionStack\Laravel\Tests\Fixtures\Query\OrderResource;
use FusionStack\Laravel\Tests\Fixtures\Query\RenameClientsToCustomers;
use FusionStack\Laravel\Tests\Fixtures\Query\RenameOrderAmountToTotal;
use FusionStack\Laravel\Versioning\ApiVersion;
use FusionStack\Laravel\Versioning\VersionChange;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

enum OpenApiErrorCode: string implements ErrorCode
{
    #[Description('The order has shipped.')]
    case OrderNotCancellable = 'order_not_cancellable';
    case OrderLocked = 'order_locked';
    // Replaces the package's description of the same code.
    #[Description('Our own wording.')]
    case NotFound = 'not_found';

    public function status(): int
    {
        return $this === self::NotFound ? 404 : 409;
    }

    public function title(): string
    {
        return 'Order locked';
    }
}

#[Describe('data.type', 'Always orders.')]
final class OpenApiStoreOrderRequest extends ApiRequest
{
    public function describe(): array
    {
        return ['total' => ['example' => 4200], 'customer' => 'Who places it.'];
    }

    public function rules(): array
    {
        return [
            'data.type' => ['required', 'in:orders'],
            'data.attributes.total' => ['required', 'integer', 'min:0'],
            'data.attributes.status' => ['nullable', 'string', 'max:20'],
            'data.relationships.customer.data.id' => ['required', 'exists:customers,id'],
            // A parent rule after its children: the example keeps them rather than an empty list.
            'data' => ['required', 'array'],
        ];
    }
}

final class OpenApiOrderController
{
    // The model has no #[UseResource], so the endpoint names the resource.
    #[Endpoint('List orders', tags: ['sales'], resource: OrderResource::class)]
    public function index(OrderQuery $query): AnonymousResourceCollection
    {
        return OrderResource::collection($query->paginate());
    }

    public function show(OrderQuery $query, string $id): OrderResource
    {
        return new OrderResource($query->find($id));
    }

    public function store(OpenApiStoreOrderRequest $request): OrderResource
    {
        return new OrderResource(new Order);
    }

    #[RequiresScope('orders:write', 'Change orders.')]
    public function cancel(string $id): OrderResource
    {
        return new OrderResource(new Order);
    }

    #[Endpoint(hidden: true)]
    public function internal(): array
    {
        return [];
    }
}

final class OpenApiTag extends Model
{
    protected $table = 'tags';

    protected $casts = ['labels' => 'json'];
}

#[Describe('labels', example: ['urgent'])]
#[Describe('slug', example: 'urgent')]
#[Describe('settings', example: ['colour' => 'red'])]
#[Describe('thumbnail_url', example: 'https://example.com/tag.png', nullable: true)]
#[Describe('owner', nullable: true)]
final class OpenApiTagResource extends JsonApiResource
{
    public array $attributes = ['labels', 'slug', 'settings', 'thumbnail_url', 'uses'];

    public array $relationships = ['owner'];

    /**
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return ['uses' => ['example' => 3, 'nullable' => true]];
    }
}

#[Describe('uses', example: 3, nullable: true)]
final class OpenApiStoreTagRequest extends ApiRequest
{
    public function rules(): array
    {
        return ['data.attributes.uses' => ['required', 'integer', 'min:1']];
    }
}

final class OpenApiTagController
{
    #[Endpoint('Get a tag', resource: OpenApiTagResource::class)]
    public function show(string $id): OpenApiTagResource
    {
        return new OpenApiTagResource(new OpenApiTag);
    }

    #[Endpoint('Create a tag', resource: OpenApiTagResource::class)]
    public function store(OpenApiStoreTagRequest $request): OpenApiTagResource
    {
        return new OpenApiTagResource(new OpenApiTag);
    }
}

#[Describe('q', 'The text to find.')]
#[Describe('types', 'Which record types to search.')]
#[Describe('limit', 'Results per type.')]
#[Describe('filter.status', 'Only records with this status.')]
final class OpenApiSearchRequest extends ApiRequest
{
    public function rules(): array
    {
        return [
            'q' => ['required', 'string', 'max:100'],
            'types' => ['sometimes', 'array'],
            'types.*' => ['string', 'in:orders,customers'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'filter.status' => ['sometimes', 'string'],
        ];
    }
}

final class OpenApiSearchController
{
    #[Endpoint('Search', 'Finds orders and customers.')]
    public function index(OpenApiSearchRequest $request): array
    {
        return $request->validated();
    }
}

final class OpenApiLegacyOrderController
{
    #[Endpoint('Cancel an order, without scopes')]
    public function __invoke(string $id): array
    {
        return [];
    }
}

final class OpenApiFreezeCancel extends VersionChange
{
    public array $legacyControllers = ['orders.cancel' => OpenApiLegacyOrderController::class];
}

final class OpenApiAddCustomerOrders extends VersionChange
{
    public array $addedRoutes = ['customers.orders'];
}

final class OpenApiRemoveOrderSummary extends VersionChange
{
    public array $removedRoutes = ['orders.summary'];
}

/*
 * 2026-01-01  oldest: orders call total `amount`, customers are `clients` and an order's customer is its `buyer`
 * 2026-06-01  latest: renames those, adds customers.orders, removes orders.summary and freezes orders.cancel
 */
beforeEach(function (): void {
    config(['api.versions' => [
        'enabled' => true,
        'latest' => '2026-06-01',
        'changes' => [
            '2026-01-01' => [],
            '2026-06-01' => [RenameOrderAmountToTotal::class, RenameClientsToCustomers::class, OpenApiAddCustomerOrders::class, OpenApiRemoveOrderSummary::class, OpenApiFreezeCancel::class],
        ],
    ]]);

    Schema::create('customers', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->timestamps();
    });
    Schema::create('orders', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('customer_id');
        $table->string('reference');
        $table->string('status')->nullable();
        $table->integer('total');
        $table->timestamps();
    });

    Route::middleware('fusion-stack')->group(function (): void {
        // First, so its resource schema is built before any route that knows the model.
        Route::post('orders', [OpenApiOrderController::class, 'store'])->name('orders.store');
        Route::get('orders', [OpenApiOrderController::class, 'index'])->name('orders.index');
        Route::get('orders/{id}', [OpenApiOrderController::class, 'show'])->name('orders.show');
        Route::post('orders/{id}/cancel', [OpenApiOrderController::class, 'cancel'])->name('orders.cancel');
        Route::get('orders/{id}/summary', fn () => [])->name('orders.summary');
        Route::get('customers/{customer}/orders', fn () => [])->name('customers.orders');
        Route::get('internal', [OpenApiOrderController::class, 'internal']);
    });
    Route::get('outside', fn () => []);
});

afterEach(function (): void {
    Relation::morphMap([], false);
});

function openApi(?string $version): array
{
    return json_decode(json_encode(app(Generator::class)->generate($version === null ? null : ApiVersion::fromString($version)), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
}

function parameterNames(array $operation): array
{
    return array_column($operation['parameters'] ?? [], 'name');
}

it('lists only the routes each version has', function (): void {
    expect(array_keys(openApi('2026-06-01')['paths']))->toBe(['/customers/{customer}/orders', '/orders', '/orders/{id}', '/orders/{id}/cancel'])
        ->and(array_keys(openApi('2026-01-01')['paths']))->toBe(['/orders', '/orders/{id}', '/orders/{id}/cancel', '/orders/{id}/summary']);
});

it('describes resources in each version\'s names, typed from the model\'s columns', function (): void {
    $latest = openApi('2026-06-01')['components']['schemas'];
    $old = openApi('2026-01-01')['components']['schemas'];

    expect($latest['OrdersResource']['properties']['attributes']['properties'])->toBe([
        'reference' => ['type' => 'string'],
        'status' => [
            'type' => ['string', 'null'],
            'description' => 'Where the order is.',
            'enum' => ['pending', 'paid', 'shipped'],
            'x-enumDescriptions' => ['pending' => 'Awaiting payment', 'paid' => 'Paid, not shipped', 'shipped' => 'On its way'],
        ],
        // describe() wins over the attribute.
        'total' => ['type' => 'integer', 'description' => 'In pence.'],
    ])
        ->and($latest['OrdersResource']['properties']['relationships']['properties']['customer']['description'])->toBe('Who placed it.')
        // Older versions describe the same fields under their old names.
        ->and($old['OrdersResource']['properties']['attributes']['properties']['amount']['description'])->toBe('In pence.')
        ->and($old['OrdersResource']['properties']['relationships']['properties']['buyer']['description'])->toBe('Who placed it.')
        ->and($latest['OrdersResource']['properties']['relationships']['properties']['customer']['properties']['data']['oneOf'][0]['properties']['type'])
        ->toBe(['type' => 'string', 'const' => 'customers'])
        ->and(array_keys($old['OrdersResource']['properties']['attributes']['properties']))->toBe(['reference', 'status', 'amount'])
        ->and(array_keys($old['OrdersResource']['properties']['relationships']['properties']))->toBe(['buyer'])
        ->and($old['OrdersResource']['properties']['relationships']['properties']['buyer']['properties']['data']['oneOf'][0]['properties']['type'])
        ->toBe(['type' => 'string', 'const' => 'clients'])
        ->and($old)->toHaveKey('ClientsResource')->not->toHaveKey('CustomersResource')
        ->and($old['ClientsResource']['properties']['relationships']['properties']['orders']['properties']['data']['type'])->toBe('array');
});

it('documents ApiQuery parameters in each version\'s names', function (): void {
    $latest = openApi('2026-06-01')['paths']['/orders']['get'];
    $old = openApi('2026-01-01')['paths']['/orders']['get'];
    $include = fn (array $operation): string => collect($operation['parameters'])->firstWhere('name', 'include')['description'];
    $sort = fn (array $operation): string => collect($operation['parameters'])->firstWhere('name', 'sort')['description'];
    $param = fn (array $operation, string $name): array => collect($operation['parameters'])->firstWhere('name', $name);

    expect(parameterNames($latest))->toContain('fields[orders]', 'fields[customers]', 'filter[status]', 'filter[status][in]', 'filter[total][gte]', 'page[after]', 'Api-Version')
        ->and(parameterNames($old))->toContain('fields[clients]', 'filter[amount][gte]')
        ->not->toContain('fields[customers]', 'filter[total][gte]')
        ->and($include($latest))->toContain('customer.orders')
        ->and($include($old))->toContain('buyer.orders')
        ->and($sort($old))->toContain('amount, reference')
        // Lists are arrays in form style, so generators can type them; enums in the version's names.
        ->and($param($old, 'sort'))->toMatchArray(['style' => 'form', 'explode' => false])
        ->and($param($old, 'sort')['schema']['items']['enum'])->toContain('amount', '-amount', 'reference')->not->toContain('total', '-total')
        ->and($param($old, 'include')['schema']['items']['enum'])->toContain('buyer', 'buyer.orders')->not->toContain('customer')
        ->and($param($old, 'fields[clients]')['schema']['items']['enum'])->toContain('orders')
        ->and($param($latest, 'filter[status][in]')['schema'])->toBe(['type' => 'array', 'items' => ['type' => 'string']])
        ->and($param($latest, 'filter[status]')['schema'])->toBe(['type' => 'string'])
        ->and($latest['summary'])->toBe('List orders')
        ->and($latest['tags'])->toBe(['sales'])
        // A single resource takes include and fields, but not filters, sorts or pages.
        ->and(parameterNames(openApi('2026-06-01')['paths']['/orders/{id}']['get']))->toBe(['id', 'include', 'fields[orders]', 'fields[customers]', 'Api-Version']);
});

it('turns form request rules into a request body in each version\'s names', function (): void {
    $schema = fn (string $version): array => openApi($version)['paths']['/orders']['post']['requestBody']['content']['application/vnd.api+json']['schema']['properties']['data'];
    $latest = $schema('2026-06-01');
    $old = $schema('2026-01-01');

    expect($latest['required'])->toBe(['type', 'attributes', 'relationships'])
        ->and($latest['properties']['type'])->toBe(['enum' => ['orders'], 'description' => 'Always orders.'])
        ->and($latest['properties']['relationships']['properties']['customer']['description'])->toBe('Who places it.')
        ->and($old['properties']['relationships']['properties']['buyer']['description'])->toBe('Who places it.')
        ->and($old['properties']['attributes']['properties']['amount']['examples'])->toBe([4200])
        ->and($latest['properties']['attributes'])->toBe([
            'type' => 'object',
            'properties' => [
                'total' => ['minimum' => 0, 'type' => 'integer', 'examples' => [4200]],
                'status' => ['maxLength' => 20, 'type' => ['string', 'null']],
            ],
            'required' => ['total'],
        ])
        // `exists` gives no type: the field is any value, `{}`, as `[]` is not a valid schema.
        ->and(json_encode(app(Generator::class)->generate(ApiVersion::fromString('2026-06-01'))))->toContain('"data":{"type":"object","properties":{"id":{}},"required":["id"]}')
        ->and(array_keys($old['properties']['attributes']['properties']))->toBe(['amount', 'status'])
        ->and($old['properties']['attributes']['required'])->toBe(['amount'])
        ->and(array_keys($old['properties']['relationships']['properties']))->toBe(['buyer']);
});

it('documents statuses, scopes and errors', function (): void {
    config(['api.openapi.error_codes' => [OpenApiErrorCode::class]]);
    $document = openApi('2026-06-01');
    $store = $document['paths']['/orders']['post'];
    $cancel = $document['paths']['/orders/{id}/cancel']['post'];

    expect(array_keys($store['responses']))->toBe([201, 400, 409, 410, 422, 429])
        ->and(parameterNames($store))->toBe(['Api-Version', 'Idempotency-Key'])
        ->and(array_keys($cancel['responses']))->toBe([200, 400, 401, 403, 404, 409, 410, 429])
        ->and($cancel['security'])->toBe([['bearer' => ['orders:write']]])
        ->and($document['paths']['/orders/{id}']['get']['security'])->toBe([[], ['bearer' => []]])
        ->and($document['components']['schemas']['Error']['properties']['code']['enum'])
        ->toContain('order_not_cancellable', ...array_map(fn (ApiErrorCode $code): string => $code->value, ApiErrorCode::cases()))
        ->and($document['info'])->toMatchArray(['version' => '2026-06-01'])
        ->and($document['components']['schemas']['Error']['properties']['code']['x-enumDescriptions'])->toMatchArray([
            'insufficient_scope' => "403: The API key lacks a scope the endpoint requires. The error's meta lists the required scope.",
            'order_not_cancellable' => '409: The order has shipped.',
            // Without a description, the title.
            'order_locked' => '409: Order locked.',
            'not_found' => '404: Our own wording.',
        ])
        // Every code is described, and listed once.
        ->and(array_keys($document['components']['schemas']['Error']['properties']['code']['x-enumDescriptions']))
        ->toBe($document['components']['schemas']['Error']['properties']['code']['enum'])
        ->and($cancel['description'])->toBe('Requires the `orders:write` scope: Change orders.')
        ->and($document['components']['securitySchemes']['bearer']['description'])->toEndWith("Scopes:\n\n- `orders:write`: Change orders.");
});

it('generates without versions while versioning is off', function (): void {
    config(['api.versions.enabled' => false]);

    $document = openApi(null);

    expect($document['paths'])->toHaveKeys(['/orders', '/orders/{id}/summary', '/customers/{customer}/orders'])
        ->and(parameterNames($document['paths']['/orders/{id}']['get']))->not->toContain('Api-Version');
});

it('writes the document for a version from the command', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'openapi');

    $this->artisan('api:openapi', ['--api-version' => '2026-01-01', '--output' => $path])->assertSuccessful();

    $document = json_decode((string) file_get_contents($path), true);
    unlink($path);

    expect($document['openapi'])->toBe('3.1.0')
        ->and($document['info']['version'])->toBe('2026-01-01')
        ->and($document['paths'])->toHaveKey('/orders/{id}/summary');

    $this->artisan('api:openapi', ['--api-version' => '2025-01-01'])
        ->expectsOutputToContain('Unknown API version [2025-01-01]')
        ->assertFailed();
});

it('documents the legacy action that serves a frozen route', function (): void {
    $latest = openApi('2026-06-01')['paths']['/orders/{id}/cancel']['post'];
    $old = openApi('2026-01-01')['paths']['/orders/{id}/cancel']['post'];

    expect($latest['security'])->toBe([['bearer' => ['orders:write']]])
        ->and($latest['responses'][200]['content'])->toHaveKey('application/vnd.api+json')
        ->and($old['summary'])->toBe('Cancel an order, without scopes')
        ->and($old['security'])->toBe([[], ['bearer' => []]])
        ->and($old['responses'][200]['content'])->toBe(['application/json' => ['schema' => ['type' => 'object']]]);
});

it('shows examples made with the model factory, in each version\'s shapes', function (): void {
    // The morph map tells the generator which model POST /orders creates, as it has no ApiQuery.
    Relation::morphMap(['orders' => Order::class]);

    $latest = openApi('2026-06-01')['paths'];
    $old = openApi('2026-01-01')['paths'];
    $response = fn (array $paths, string $path): array => $paths[$path]['get']['responses'][200]['content']['application/vnd.api+json']['example'];
    $body = fn (array $paths): array => $paths['/orders']['post']['requestBody']['content']['application/vnd.api+json']['example'];

    $order = $response($latest, '/orders/{id}')['data'];

    expect($order)->toMatchArray(['id' => '1', 'type' => 'orders'])
        ->and(array_keys($order['attributes']))->toBe(['reference', 'status', 'total'])
        ->and($order['attributes']['total'])->toBeInt()->toBeGreaterThanOrEqual(100)
        // Collections show one resource in a list.
        ->and($response($latest, '/orders')['data'])->toBe([$order])
        // Older versions see their own names, for the same values.
        ->and($response($old, '/orders/{id}')['data']['attributes'])->toBe([
            'reference' => $order['attributes']['reference'],
            'status' => $order['attributes']['status'],
            'amount' => $order['attributes']['total'],
        ])
        // Request bodies take the factory's values, and the rules' for fields it has no value for.
        ->and($body($latest))->toBe(['data' => [
            'type' => 'orders',
            // A described example wins over the factory's value.
            'attributes' => ['total' => 4200, 'status' => $order['attributes']['status']],
            'relationships' => ['customer' => ['data' => ['id' => '1']]],
        ]])
        ->and($body($old))->toEqual(['data' => [
            'type' => 'orders',
            'attributes' => ['status' => $order['attributes']['status'], 'amount' => 4200],
            'relationships' => ['buyer' => ['data' => ['id' => '1']]],
        ]])
        // The same document every time, without saving anything.
        ->and(openApi('2026-06-01'))->toBe(openApi('2026-06-01'))
        ->and(Order::query()->count() + Customer::query()->count())->toBe(0);
});

it('makes rule examples that pass the rules', function (): void {
    expect(RuleSchema::example(['required', 'in:paid,pending']))->toBe('paid')
        ->and(RuleSchema::example('required|integer|min:5'))->toBe(5)
        ->and(RuleSchema::example('string|size:3'))->toBe('exa')
        ->and(RuleSchema::example('string|min:10'))->toBe('examplexxx')
        ->and(RuleSchema::example(['email']))->toBe('user@example.com')
        ->and(RuleSchema::example(['nullable', 'boolean']))->toBeTrue();
});

it('types JSON casts and fields that are not columns by their example', function (): void {
    Schema::create('tags', function (Blueprint $table): void {
        $table->id();
        $table->text('labels');
    });
    Relation::morphMap(['open_api_tags' => OpenApiTag::class]);
    Route::middleware('fusion-stack')->get('tags/{id}', [OpenApiTagController::class, 'show']);
    Route::middleware('fusion-stack')->post('tags', [OpenApiTagController::class, 'store']);

    $document = openApi('2026-06-01');
    $resource = array_values(array_filter($document['components']['schemas'], fn (array $s): bool => isset($s['properties']['attributes']['properties']['labels'])))[0]['properties'];
    $attributes = $resource['attributes']['properties'];
    $body = $document['paths']['/tags']['post']['requestBody']['content']['application/vnd.api+json']['schema']['properties']['data']['properties']['attributes']['properties'];

    // A JSON cast on a text column is not a string.
    expect($attributes['labels'])->toBe(['examples' => [['urgent']], 'type' => 'array', 'items' => ['type' => 'string']])
        ->and($attributes['slug'])->toBe(['examples' => ['urgent'], 'type' => 'string'])
        ->and($attributes['settings'])->toBe(['examples' => [['colour' => 'red']], 'type' => 'object'])
        // Fields that are not columns can be nullable, from the attribute or describe().
        ->and($attributes['thumbnail_url'])->toBe(['examples' => ['https://example.com/tag.png'], 'type' => ['string', 'null']])
        ->and($attributes['uses'])->toBe(['examples' => [3], 'type' => ['integer', 'null']])
        // Request bodies follow their rules, and a relationship object is never null.
        ->and($body['uses']['type'])->toBe('integer')
        ->and($resource['relationships']['properties']['owner']['type'])->toBe('object');
});

it('documents a GET endpoint\'s form request rules as query parameters, not a body', function (): void {
    Route::middleware('fusion-stack')->get('search', [OpenApiSearchController::class, 'index']);

    $operation = openApi(null)['paths']['/search']['get'];
    $param = fn (string $name): array => collect($operation['parameters'])->firstWhere('name', $name);

    expect($operation)->not->toHaveKey('requestBody')
        ->and(parameterNames($operation))->toContain('q', 'types', 'limit', 'filter[status]')->not->toContain('types.*', 'filter')
        ->and($param('q'))->toBe(['name' => 'q', 'in' => 'query', 'description' => 'The text to find.', 'required' => true, 'schema' => ['maxLength' => 100, 'type' => 'string']])
        ->and($param('types'))->toMatchArray(['style' => 'form', 'explode' => false])->not->toHaveKey('required')
        ->and($param('types')['schema']['items']['enum'])->toBe(['orders', 'customers'])
        ->and($param('limit')['schema'])->toMatchArray(['type' => 'integer', 'minimum' => 1, 'maximum' => 20])
        ->and($param('filter[status]')['description'])->toBe('Only records with this status.')
        ->and(array_keys($operation['responses']))->toContain(422)->not->toContain(409);
});

it('reads a comma-separated list for a GET form request\'s array field', function (): void {
    Route::middleware('fusion-stack')->get('search', [OpenApiSearchController::class, 'index']);

    $this->getJson('/search?q=pipe&types=orders,customers&limit=5')
        ->assertOk()
        ->assertExactJson(['q' => 'pipe', 'types' => ['orders', 'customers'], 'limit' => '5']);

    $this->getJson('/search?types=orders,invoices')
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.source.parameter', 'q')
        ->assertJsonPath('errors.1.source.parameter', 'types[1]');
});
