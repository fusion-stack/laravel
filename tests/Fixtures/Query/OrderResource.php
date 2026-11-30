<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Tests\Fixtures\Query;

use Illuminate\Http\Resources\JsonApi\JsonApiResource;

final class OrderResource extends JsonApiResource
{
    public array $attributes = ['reference', 'status', 'total'];

    public array $relationships = ['customer' => CustomerResource::class];
}
