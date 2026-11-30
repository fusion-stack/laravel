<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Tests\Fixtures\Query;

use FusionStack\Laravel\Versioning\RequestContext;
use FusionStack\Laravel\Versioning\ResponseContext;
use FusionStack\Laravel\Versioning\VersionChange;

final class RenameCustomerPurchasesToOrders extends VersionChange
{
    public array $resources = ['customers'];

    public function transformRequest(array $payload, RequestContext $context): array
    {
        return $this->renameRelationship($payload, 'purchases', 'orders');
    }

    public function transformResponse(array $document, ResponseContext $context): array
    {
        return $this->renameRelationship($document, 'orders', 'purchases');
    }
}
