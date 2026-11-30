<?php

declare(strict_types=1);

use FusionStack\Laravel\Tests\Fixtures\Query\Customer;
use FusionStack\Laravel\Tests\Fixtures\Query\OffsetOrderQuery;
use FusionStack\Laravel\Tests\Fixtures\Query\Order;
use FusionStack\Laravel\Tests\Fixtures\Query\OrderQuery;
use FusionStack\Laravel\Tests\Fixtures\Query\OrderResource;
use FusionStack\Laravel\Tests\Fixtures\Query\RenameClientsToCustomers;
use FusionStack\Laravel\Tests\Fixtures\Query\RenameCustomerPurchasesToOrders;
use FusionStack\Laravel\Tests\Fixtures\Query\RenameOrderAmountToTotal;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/*
 * Orders (id: reference, customer, status, total). Order 6 is hidden by the query's scope.
 * Totals tie at 300 three ways, so sorts must break ties by id.
 */
beforeEach(function (): void {
    config(['api.request_id.enabled' => false]);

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

    Customer::query()->insert([['name' => 'Ada'], ['name' => 'Grace']]);
    foreach ([
        [1, 'paid', 100], [1, 'shipped', 300], [2, 'paid', 300], [2, 'pending', 50],
        [1, 'paid', 200], [2, 'hidden', 999], [2, 'paid', 300],
    ] as $i => [$customer, $status, $total]) {
        Order::query()->create(['customer_id' => $customer, 'reference' => sprintf('ORD-%02d', $i + 1), 'status' => $status, 'total' => $total]);
    }

    Route::middleware('fusion-stack')->group(function (): void {
        Route::get('orders', fn (OrderQuery $query) => OrderResource::collection($query->paginate()));
        Route::get('orders/{id}', fn (OrderQuery $query, string $id) => new OrderResource($query->find($id)));
        Route::get('offset-orders', fn (OffsetOrderQuery $query) => OrderResource::collection($query->paginate()));
        Route::get('counted-orders', fn (OffsetOrderQuery $query) => OrderResource::collection($query->withTotal(true)->paginate()));
    });
});

function ids(TestResponse $response): array
{
    return array_map(intval(...), array_column($response->json('data'), 'id'));
}

it('lists records within the scope, by primary key, with JSON:API page links', function (): void {
    $response = $this->getJson('orders')->assertOk();

    expect(ids($response))->toBe([1, 2, 3, 4, 5, 7])
        ->and($response->json('links'))->toBe(['first' => url('orders').'?page%5Bsize%5D=25', 'prev' => null, 'next' => null])
        ->and($response->json('meta'))->toBe(['page' => ['size' => 25]]);
});

it('walks cursor pages forwards and back across ties', function (string $sort, array $pages): void {
    $response = $this->getJson("orders?sort={$sort}&page[size]=2");
    $seen = [ids($response)];

    while (($next = $response->json('links.next')) !== null) {
        $response = $this->getJson($next)->assertOk();
        $seen[] = ids($response);
    }

    expect($seen)->toBe($pages);

    $back = $this->getJson($response->json('links.prev'))->assertOk();
    expect(ids($back))->toBe($pages[count($pages) - 2]);
})->with([
    'ascending, tie across a page boundary' => ['total', [[4, 1], [5, 2], [3, 7]]],
    'mixed directions' => ['-total,reference', [[2, 3], [7, 5], [1, 4]]],
]);

it('keeps the other query parameters in page links', function (): void {
    $next = $this->getJson('orders?filter[status][in]=paid,shipped&sort=-total&include=customer&page[size]=1')->json('links.next');

    parse_str((string) parse_url($next, PHP_URL_QUERY), $query);

    expect($query)->toMatchArray(['filter' => ['status' => ['in' => 'paid,shipped']], 'sort' => '-total', 'include' => 'customer'])
        ->and($query['page'])->toHaveKeys(['size', 'after']);
});

it('filters', function (string $query, array $ids): void {
    expect(ids($this->getJson("orders?{$query}")->assertOk()))->toBe($ids);
})->with([
    'equals' => ['filter[status]=paid', [1, 3, 5, 7]],
    'in' => ['filter[status][in]=paid,pending', [1, 3, 4, 5, 7]],
    'range' => ['filter[total][gte]=200&filter[total][lt]=300', [5]],
    'custom filter' => ['filter[reference]=ORD-07', [7]],
    'filters cannot reach past the scope' => ['filter[status]=hidden', []],
]);

it('rejects query parameters that are not allowed', function (string $query, string $code, string $parameter): void {
    $this->getJson("orders?{$query}")
        ->assertStatus(400)
        ->assertJsonPath('errors.0.code', $code)
        ->assertJsonPath('errors.0.source', ['parameter' => $parameter]);
})->with([
    'unknown include' => ['include=customer.secrets', 'invalid_include', 'include'],
    'include not from the primary resource' => ['include=orders', 'invalid_include', 'include'],
    'unknown field' => ['fields[orders]=secret', 'invalid_fieldset', 'fields[orders]'],
    'unknown fieldset type' => ['fields[secrets]=a', 'invalid_fieldset', 'fields[secrets]'],
    'unknown filter' => ['filter[secret]=1', 'invalid_filter', 'filter[secret]'],
    'operator not allowed' => ['filter[status][gte]=a', 'invalid_filter', 'filter[status][gte]'],
    'operator not allowed by a custom filter' => ['filter[reference][in]=a', 'invalid_filter', 'filter[reference][in]'],
    'nested value' => ['filter[status][eq][x]=1', 'invalid_filter', 'filter[status][eq]'],
    'unknown sort' => ['sort=created_at', 'invalid_sort', 'sort'],
    'page size zero' => ['page[size]=0', 'invalid_page', 'page[size]'],
    'page size over the maximum' => ['page[size]=101', 'invalid_page', 'page[size]'],
    'page size not a number' => ['page[size]=ten', 'invalid_page', 'page[size]'],
    'page number with cursor pagination' => ['page[number]=2', 'invalid_page', 'page[number]'],
    'garbage cursor' => ['page[after]=garbage', 'invalid_page', 'page[after]'],
    'both cursors' => ['page[after]=a&page[before]=b', 'invalid_page', 'page[before]'],
]);

it('rejects a cursor from a different sort', function (): void {
    $next = $this->getJson('orders?sort=total&page[size]=2')->json('links.next');
    parse_str((string) parse_url($next, PHP_URL_QUERY), $query);

    $this->getJson('orders?sort=reference&page[after]='.$query['page']['after'])
        ->assertStatus(400)
        ->assertJsonPath('errors.0.code', 'invalid_page');
});

it('includes relationships, allowing parents of listed paths, without N+1 queries', function (): void {
    DB::enableQueryLog();
    $response = $this->getJson('orders?include=customer.orders')->assertOk();

    expect(collect($response->json('included'))->pluck('type')->unique()->sort()->values()->all())->toBe(['customers', 'orders'])
        ->and(DB::getQueryLog())->toHaveCount(3);

    $this->getJson('orders?include=customer')->assertOk()->assertJsonPath('included.0.type', 'customers');
});

it('limits include depth', function (): void {
    config(['api.query.max_include_depth' => 1]);

    $this->getJson('orders?include=customer')->assertOk();
    $this->getJson('orders?include=customer.orders')->assertStatus(400)->assertJsonPath('errors.0.code', 'invalid_include');
});

it('applies allowed sparse fieldsets', function (): void {
    // Ties break by id in the direction of the last sort, so order 7 leads the 300s.
    $this->getJson('orders?fields[orders]=reference&sort=-total&page[size]=1')
        ->assertOk()
        ->assertJsonPath('data.0.attributes', ['reference' => 'ORD-07']);
});

it('finds one record within the scope', function (): void {
    $this->getJson('orders/1?include=customer')->assertOk()->assertJsonPath('included.0.attributes.name', 'Ada');
    $this->getJson('orders/6')->assertNotFound()->assertJsonPath('errors.0.code', 'not_found');
    $this->getJson('orders/1?include=secrets')->assertStatus(400);
});

it('paginates by offset', function (string $uri, array $links, array $meta): void {
    $response = $this->getJson($uri.'?page[size]=2&page[number]=2')->assertOk();
    $url = fn (int $number) => url($uri)."?page%5Bsize%5D=2&page%5Bnumber%5D={$number}";

    expect(ids($response))->toBe([3, 4])
        ->and($response->json('links'))->toBe(array_map($url, $links))
        ->and($response->json('meta'))->toBe(['page' => $meta]);
})->with([
    'without a total' => ['offset-orders', ['first' => 1, 'prev' => 1, 'next' => 3], ['number' => 2, 'size' => 2]],
    'with a total' => ['counted-orders', ['first' => 1, 'prev' => 1, 'next' => 3, 'last' => 3], ['number' => 2, 'size' => 2, 'total' => 6]],
]);

it('rejects cursor parameters with offset pagination', function (): void {
    $this->getJson('offset-orders?page[after]=x')->assertStatus(400)->assertJsonPath('errors.0.source.parameter', 'page[after]');
});

/*
 * Version history for the translation tests:
 *   2026-01-01  orders have `amount` and `buyer`; customers are `clients` with `purchases`
 *   2026-06-01  `clients` renamed to `customers`, `buyer` to `customer`
 *   2026-11-30  `amount` renamed to `total`, `purchases` to `orders` (latest)
 * The 2026-11-30 changes are scoped to the latest type names, so translating `fields[clients]`
 * and `include=buyer.purchases` must follow the type rename and the relationship to customers.
 */
function versionedQueries(): void
{
    config(['api.versions' => [
        'enabled' => true,
        'latest' => '2026-11-30',
        'changes' => [
            '2026-01-01' => [],
            '2026-06-01' => [RenameClientsToCustomers::class],
            '2026-11-30' => [RenameOrderAmountToTotal::class, RenameCustomerPurchasesToOrders::class],
        ],
    ]]);
}

it('translates query parameters from an older version, keeping its names in page links', function (): void {
    versionedQueries();
    $headers = ['Api-Version' => '2026-01-01'];

    $response = $this->getJson('orders?sort=-amount&filter[amount][gte]=200&include=buyer.purchases'
        .'&fields[orders]=reference,amount,buyer&fields[clients]=name,purchases&page[size]=2', $headers)->assertOk();
    $client = collect($response->json('included'))->firstWhere('type', 'clients');

    expect(ids($response))->toBe([7, 3])
        ->and($response->json('data.0.attributes'))->toBe(['reference' => 'ORD-07', 'amount' => 300])
        ->and(array_keys($response->json('data.0.relationships')))->toBe(['buyer'])
        ->and($client['attributes'])->toBe(['name' => 'Grace'])
        ->and(array_keys($client['relationships']))->toBe(['purchases']);

    parse_str((string) parse_url($next = $response->json('links.next'), PHP_URL_QUERY), $query);

    expect(Arr::except($query, 'page'))->toBe([
        'sort' => '-amount',
        'filter' => ['amount' => ['gte' => '200']],
        'include' => 'buyer.purchases',
        'fields' => ['orders' => 'reference,amount,buyer', 'clients' => 'name,purchases'],
    ])->and(ids($this->getJson($next, $headers)->assertOk()))->toBe([2, 5]);
});

it('translates only the changes after the pinned version', function (): void {
    versionedQueries();

    $this->getJson('orders?sort=amount&include=customer.purchases&page[size]=1', ['Api-Version' => '2026-06-01'])
        ->assertOk()
        ->assertJsonPath('data.0.id', '4')
        ->assertJsonPath('included.0.type', 'customers');

    $this->getJson('orders?sort=amount', ['Api-Version' => '2026-11-30'])
        ->assertStatus(400)
        ->assertJsonPath('errors.0.detail', 'Results cannot be sorted by [amount]. Available: total, reference.');
});

it('names fields in errors as the pinned version does', function (string $query, string $parameter, string $detail): void {
    versionedQueries();

    $this->getJson("orders?{$query}", ['Api-Version' => '2026-01-01'])
        ->assertStatus(400)
        ->assertJsonPath('errors.0.source', ['parameter' => $parameter])
        ->assertJsonPath('errors.0.detail', $detail);
})->with([
    'operator' => ['filter[amount][eq]=1', 'filter[amount][eq]', '[amount] does not support [eq]. Available: gte, lte, gt, lt.'],
    'filter' => ['filter[secret]=1', 'filter[secret]', '[secret] is not a filter. Available: status, amount, reference.'],
    'sort' => ['sort=secret', 'sort', 'Results cannot be sorted by [secret]. Available: amount, reference.'],
    'include' => ['include=buyer.secrets', 'include', '[buyer.secrets] cannot be included. Available: buyer.purchases.'],
    'field' => ['fields[clients]=secret', 'fields[clients]', '[secret] is not a field of clients. Available: name, purchases.'],
    'fieldset type' => ['fields[secrets]=a', 'fields[secrets]', '[secrets] has no fields to select. Available: orders, clients.'],
]);
