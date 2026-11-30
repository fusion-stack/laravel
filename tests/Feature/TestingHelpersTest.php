<?php

declare(strict_types=1);

use FusionStack\Laravel\Auth\ApiKey;
use FusionStack\Laravel\Auth\RequiresScope;
use FusionStack\Laravel\Errors\ApiErrorCode;
use FusionStack\Laravel\Testing\InteractsWithApi;
use FusionStack\Laravel\Testing\TransformsVersionChanges;
use FusionStack\Laravel\Tests\Fixtures\Query\Customer;
use FusionStack\Laravel\Tests\Fixtures\Query\Order;
use FusionStack\Laravel\Tests\Fixtures\Query\OrderQuery;
use FusionStack\Laravel\Tests\Fixtures\Query\OrderResource;
use FusionStack\Laravel\Tests\Fixtures\Query\RenameClientsToCustomers;
use FusionStack\Laravel\Tests\Fixtures\Query\RenameOrderAmountToTotal;
use FusionStack\Laravel\Versioning\ResponseContext;
use FusionStack\Laravel\Versioning\VersionChange;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\AssertionFailedError;

uses(InteractsWithApi::class, TransformsVersionChanges::class);

final class TestingHelpersController
{
    #[RequiresScope('orders:write')]
    public function cancel(OrderQuery $query, string $id): OrderResource
    {
        return new OrderResource($query->find($id));
    }
}

/*
 * 2026-01-01  oldest, deprecated with a sunset: orders call total `amount`, customers are `clients`
 * 2026-06-01  latest
 */
beforeEach(function (): void {
    config(['api.request_id.enabled' => false, 'api.versions' => [
        'enabled' => true,
        'latest' => '2026-06-01',
        'changes' => ['2026-01-01' => [], '2026-06-01' => [RenameOrderAmountToTotal::class, RenameClientsToCustomers::class]],
        'deprecated' => ['2026-01-01' => ['sunset' => '2099-01-01']],
    ]]);
    $this->artisan('migrate')->run();

    Schema::create('customers', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->timestamps();
    });
    Schema::create('orders', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('customer_id');
        $table->string('reference');
        $table->string('status');
        $table->integer('total');
        $table->timestamps();
    });
    Customer::query()->create(['name' => 'Ada']);
    Order::query()->create(['customer_id' => 1, 'reference' => 'ORD-1', 'status' => 'paid', 'total' => 300]);
    Order::query()->create(['customer_id' => 1, 'reference' => 'ORD-2', 'status' => 'pending', 'total' => 100]);

    Route::middleware('fusion-stack')->group(function (): void {
        Route::get('orders', fn (OrderQuery $query) => OrderResource::collection($query->paginate()));
        Route::get('orders/{id}', fn (OrderQuery $query, string $id) => new OrderResource($query->find($id)));
        Route::post('orders/{id}/cancel', [TestingHelpersController::class, 'cancel']);
        Route::post('counter', fn () => ['run' => Cache::increment('runs')]);
    });
});

it('asserts JSON:API resources and collections', function (): void {
    $this->api()->getJson('/orders/1')->assertJsonApiResource('orders', 1);
    $this->api()->getJson('/orders')->assertJsonApiCollection('orders', 2);

    expect(fn () => $this->api()->getJson('/orders/1')->assertJsonApiResource('customers'))->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->api()->getJson('/orders/1')->assertJsonApiResource('orders', 2))->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->api()->getJson('/orders')->assertJsonApiResource('orders'))->toThrow(AssertionFailedError::class, 'not a list')
        ->and(fn () => $this->api()->getJson('/orders/1')->assertJsonApiCollection('orders'))->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->api()->getJson('/orders')->assertJsonApiCollection('orders', 3))->toThrow(AssertionFailedError::class)
        // An error document is not a resource.
        ->and(fn () => $this->api()->getJson('/orders/99')->assertJsonApiResource())->toThrow(AssertionFailedError::class);
});

it('asserts API errors by code and status', function (): void {
    $this->api()->getJson('/orders/99')->assertApiError(ApiErrorCode::NotFound)->assertApiError('not_found', 404);
    $this->api()->version('1999-01-01')->getJson('/orders')->assertApiError(ApiErrorCode::InvalidApiVersion);

    expect(fn () => $this->api()->getJson('/orders/99')->assertApiError('conflict'))->toThrow(AssertionFailedError::class)
        // The code's own status must match.
        ->and(fn () => $this->api()->getJson('/orders/99')->assertApiError('not_found', 410))->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->api()->getJson('/orders/1')->assertApiError('not_found'))->toThrow(AssertionFailedError::class);
});

it('authenticates with an API key and keeps headers between requests', function (): void {
    [, $reader] = ApiKey::issue('Reader', ['orders:read']);
    [, $writer] = ApiKey::issue('Writer', ['orders:write']);
    $api = $this->api()->withKey($writer);

    $this->api()->postJson('/orders/1/cancel')->assertApiError(ApiErrorCode::Unauthenticated);
    $this->api()->withKey($reader)->postJson('/orders/1/cancel')->assertApiError(ApiErrorCode::InsufficientScope);
    $api->postJson('/orders/1/cancel')->assertJsonApiResource('orders', 1);
    // A copy: adding a version leaves $api as it was.
    $api->version('2026-01-01')->getJson('/orders/1')->assertHeader('Api-Version', '2026-01-01');
    $api->getJson('/orders/1')->assertHeader('Api-Version', '2026-06-01');
    // A later header replaces an earlier one.
    $api->version('2026-01-01')->version('2026-06-01')->getJson('/orders/1')->assertHeader('Api-Version', '2026-06-01');
});

it('asserts idempotent replays', function (): void {
    $api = $this->api()->withIdempotencyKey('key-1');

    $api->postJson('/counter')->assertNotIdempotentReplay()->assertJson(['run' => 1]);
    $api->postJson('/counter')->assertIdempotentReplay()->assertJson(['run' => 1]);
    $this->api()->withIdempotencyKey('key-2')->postJson('/counter')->assertNotIdempotentReplay();

    expect(fn () => $this->api()->postJson('/counter')->assertIdempotentReplay())->toThrow(AssertionFailedError::class)
        ->and(fn () => $api->postJson('/counter')->assertNotIdempotentReplay())->toThrow(AssertionFailedError::class);
});

it('asserts deprecation and its sunset', function (): void {
    $this->api()->version('2026-01-01')->getJson('/orders')->assertDeprecated()->assertDeprecated('2099-01-01');
    $this->api()->getJson('/orders')->assertNotDeprecated();

    expect(fn () => $this->api()->version('2026-01-01')->getJson('/orders')->assertDeprecated('2099-01-02'))->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->api()->getJson('/orders')->assertDeprecated())->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->api()->version('2026-01-01')->getJson('/orders')->assertNotDeprecated())->toThrow(AssertionFailedError::class);
});

it('snapshots each version\'s response shape', function (): void {
    $shape = fn (string $total, string $type, string $customer): array => ['data' => [
        'id' => 'string',
        'type' => 'string',
        'attributes' => ['reference' => 'string', 'status' => 'string', $total => 'integer'],
        'relationships' => [$customer => ['data' => ['type' => 'string', 'id' => 'string']]],
    ], 'included' => [[
        'id' => 'string',
        'type' => 'string',
        'attributes' => ['name' => 'string'],
    ]]];

    // Key order does not matter.
    $this->assertVersionShape('2026-06-01', '/orders/1?include=customer', array_reverse($shape('total', 'customers', 'customer'), true));
    $this->assertVersionShape('2026-01-01', '/orders/1?include=buyer', $shape('amount', 'clients', 'buyer'));

    expect(fn () => $this->assertVersionShape('2026-01-01', '/orders/1?include=buyer', $shape('total', 'clients', 'buyer')))->toThrow(AssertionFailedError::class)
        // Value types count, not only keys.
        ->and(fn () => $this->api()->getJson('/orders/1')->assertShape(['data' => ['id' => 'integer', 'type' => 'string', 'attributes' => ['reference' => 'string', 'status' => 'string', 'total' => 'integer'], 'relationships' => ['customer' => ['data' => ['type' => 'string', 'id' => 'string']]]]]))
        ->toThrow(AssertionFailedError::class);
});

it('runs one version change in isolation', function (): void {
    $document = ['data' => ['type' => 'orders', 'id' => '1', 'attributes' => ['total' => 300, 'status' => 'paid']]];

    $old = $this->assertRoundTrip(new RenameOrderAmountToTotal, $document);

    expect($old['data']['attributes'])->toBe(['amount' => 300, 'status' => 'paid'])
        ->and($this->downgradeResponse(new RenameOrderAmountToTotal, $document))->toBe($old)
        ->and($this->upgradeRequest(new RenameOrderAmountToTotal, $old))->toEqual($document);

    // A change that only downgrades does not round trip.
    $lossy = new class extends VersionChange
    {
        public function transformResponse(array $document, ResponseContext $context): array
        {
            return $this->renameAttribute($document, 'total', 'amount');
        }
    };

    expect(fn () => $this->assertRoundTrip($lossy, $document))->toThrow(AssertionFailedError::class);
});
