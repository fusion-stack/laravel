<?php

declare(strict_types=1);

use FusionStack\Laravel\Auth\RequiresScope;
use FusionStack\Laravel\Errors\ErrorCode;
use FusionStack\Laravel\Http\ApiRequest;
use FusionStack\Laravel\OpenApi\Describe;
use FusionStack\Laravel\OpenApi\Description;
use FusionStack\Laravel\OpenApi\Endpoint;
use FusionStack\Laravel\OpenApi\Generator;
use FusionStack\Laravel\Tests\Fixtures\Query\CustomerResource;
use FusionStack\Laravel\Tests\Fixtures\Query\Order;
use FusionStack\Laravel\Tests\Fixtures\Query\OrderQuery;
use FusionStack\Laravel\Tests\Fixtures\Query\OrderResource;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;

enum LintErrorCode: string implements ErrorCode
{
    #[Description('Described.')]
    case Described = 'lint_described';
    case Undescribed = 'lint_undescribed';

    public function status(): int
    {
        return 409;
    }

    public function title(): string
    {
        return 'Lint';
    }
}

final class LintStoreOrderRequest extends ApiRequest
{
    public function describe(): array
    {
        return ['total' => 'In pence.'];
    }

    public function rules(): array
    {
        return [
            'data.type' => ['required', 'in:orders'],
            'data.attributes.total' => ['required', 'integer'],
            'data.attributes.status' => ['string'],
            'data.relationships.customer.data.id' => ['required'],
        ];
    }
}

final class LintOrderController
{
    #[Endpoint('List orders')]
    public function index(OrderQuery $query): AnonymousResourceCollection
    {
        return OrderResource::collection($query->paginate());
    }

    #[RequiresScope('admin')]
    public function show(string $id): OrderResource
    {
        return new OrderResource(new Order);
    }

    // Its scope has no description here, but cancel describes it.
    #[Endpoint('Create an order')]
    #[RequiresScope('orders:write')]
    public function store(LintStoreOrderRequest $request): OrderResource
    {
        return new OrderResource(new Order);
    }

    #[Endpoint('Cancel an order')]
    #[RequiresScope('orders:write', 'Change orders.')]
    public function cancel(string $id): OrderResource
    {
        return new OrderResource(new Order);
    }

    // After cancel: a later route without the description does not undo it.
    #[Endpoint('Refund an order')]
    #[RequiresScope('orders:write')]
    public function refund(string $id): OrderResource
    {
        return new OrderResource(new Order);
    }

    #[Endpoint(hidden: true)]
    public function internal(): array
    {
        return [];
    }
}

beforeEach(function (): void {
    config(['api.versions.enabled' => false, 'api.openapi.error_codes' => [LintErrorCode::class]]);

    Route::middleware('fusion-stack')->group(function (): void {
        Route::get('orders', [LintOrderController::class, 'index']);
        Route::get('orders/{id}', [LintOrderController::class, 'show']);
        Route::post('orders', [LintOrderController::class, 'store']);
        Route::post('orders/{id}/cancel', [LintOrderController::class, 'cancel']);
        Route::post('orders/{id}/refund', [LintOrderController::class, 'refund']);
        Route::get('internal', [LintOrderController::class, 'internal']);
        Route::get('ping', #[Endpoint('Ping')] fn () => []);
        Route::get('pong', fn () => []);
    });
});

it('lists what the API reference has no description for', function (): void {
    $generator = app(Generator::class);
    $document = $generator->generate(null);
    $gaps = $generator->undocumented();
    $pong = $gaps[1]['location'] ?? '';

    expect($pong)->toMatch('#^packages/laravel/tests/Feature/DocsLintTest\.php:\d+$#')
        ->and($gaps)->toBe([
            ['kind' => 'endpoint', 'item' => 'GET /orders/{id}', 'location' => 'LintOrderController@show'],
            ['kind' => 'endpoint', 'item' => 'GET /pong', 'location' => $pong],
            ['kind' => 'error code', 'item' => 'lint_undescribed', 'location' => LintErrorCode::class],
            ['kind' => 'field', 'item' => 'customers.name', 'location' => CustomerResource::class],
            ['kind' => 'field', 'item' => 'customers.orders', 'location' => CustomerResource::class],
            ['kind' => 'field', 'item' => 'orders.customer', 'location' => LintStoreOrderRequest::class],
            ['kind' => 'field', 'item' => 'orders.reference', 'location' => OrderResource::class],
            ['kind' => 'field', 'item' => 'orders.status', 'location' => LintStoreOrderRequest::class],
            ['kind' => 'filter', 'item' => 'orders.reference', 'location' => OrderQuery::class],
            ['kind' => 'filter', 'item' => 'orders.total', 'location' => OrderQuery::class],
            ['kind' => 'scope', 'item' => 'admin', 'location' => 'LintOrderController@show'],
        ])
        // A described filter's description reaches its query parameter.
        ->and(collect($document['paths']['/orders']['get']['parameters'])->firstWhere('name', 'filter[status]')['description'])
        ->toBe('Only results whose status matches. Where the order is.')
        ->and($document['paths']['/ping']['get']['summary'])->toBe('Ping')
        // ApiQuery::describe() lists what clients may ask for, not descriptions, so only the attribute counts.
        ->and(array_keys(Describe::fieldsOf(app(OrderQuery::class))))->toBe(['status']);
});

it('warns by default, and fails with --fail or api.docs.lint set to fail', function (): void {
    $this->artisan('api:docs:lint')
        ->expectsOutputToContain('11 items have no description')
        ->assertSuccessful();

    $this->artisan('api:docs:lint', ['--fail' => true])->assertFailed();

    config(['api.docs.lint' => 'fail']);
    $this->artisan('api:docs:lint')->assertFailed();
});

it('passes when everything has a description', function (): void {
    app('router')->setRoutes(new RouteCollection);
    config(['api.openapi.error_codes' => []]);
    Route::middleware('fusion-stack')->get('ping', #[Endpoint('Ping')] fn () => []);

    $this->artisan('api:docs:lint', ['--fail' => true])
        ->expectsOutputToContain('Everything in the API reference has a description')
        ->assertSuccessful();
});
