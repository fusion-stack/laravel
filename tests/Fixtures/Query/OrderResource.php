<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Tests\Fixtures\Query;

use FusionStack\Laravel\OpenApi\Describe;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

#[Describe('status', 'Where the order is.', values: ['pending' => 'Awaiting payment', 'paid' => 'Paid, not shipped', 'shipped' => 'On its way'])]
#[Describe('total', 'Replaced by describe().')]
final class OrderResource extends JsonApiResource
{
    public array $attributes = ['reference', 'status', 'total'];

    public array $relationships = ['customer' => CustomerResource::class];

    public function describe(): array
    {
        return ['total' => 'In pence.', 'customer' => 'Who placed it.'];
    }
}
