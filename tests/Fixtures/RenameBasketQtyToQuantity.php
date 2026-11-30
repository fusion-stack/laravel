<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Tests\Fixtures;

use FusionStack\Laravel\Versioning\RequestContext;
use FusionStack\Laravel\Versioning\ResponseContext;
use FusionStack\Laravel\Versioning\VersionChange;

/** Matches a plain JSON action endpoint by route name. */
final class RenameBasketQtyToQuantity extends VersionChange
{
    public array $resources = ['baskets.*'];

    public function transformRequest(array $payload, RequestContext $context): array
    {
        return $this->renameAttribute($payload, 'qty', 'quantity');
    }

    public function transformResponse(array $document, ResponseContext $context): array
    {
        return $this->renameAttribute($document, 'quantity', 'qty');
    }
}
