<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Tests\Fixtures\Query;

use FusionStack\Laravel\Auth\ApiClient;
use FusionStack\Laravel\OpenApi\Describe;
use FusionStack\Laravel\Query\ApiQuery;
use Illuminate\Database\Eloquent\Builder;

/** @extends ApiQuery<Order> */
#[Describe('status', 'Where the order is.')]
class OrderQuery extends ApiQuery
{
    protected string $model = Order::class;

    protected array $includes = ['customer.orders'];

    protected array $fields = ['orders' => ['reference', 'status', 'total', 'customer'], 'customers' => ['name', 'orders']];

    protected array $filters = [
        'status' => ['eq', 'in'],
        'total' => ['gte', 'lte', 'gt', 'lt'],
        'reference' => ReferencePrefix::class,
    ];

    protected array $sorts = ['total', 'reference'];

    // Every caller is scoped away from hidden orders.
    protected function scope(Builder $query, ?ApiClient $client): void
    {
        $query->where('status', '!=', 'hidden');
    }
}
