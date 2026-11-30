<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Tests\Fixtures\Query;

use Illuminate\Http\Resources\JsonApi\JsonApiResource;

final class CustomerResource extends JsonApiResource
{
    public array $attributes = ['name'];

    public array $relationships = ['orders' => OrderResource::class];
}
