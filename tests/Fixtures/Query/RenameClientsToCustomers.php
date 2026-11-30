<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Tests\Fixtures\Query;

use FusionStack\Laravel\Versioning\RequestContext;
use FusionStack\Laravel\Versioning\ResponseContext;
use FusionStack\Laravel\Versioning\VersionChange;

final class RenameClientsToCustomers extends VersionChange
{
    public function transformRequest(array $payload, RequestContext $context): array
    {
        return $this->renameRelationship($this->renameType($payload, 'clients', 'customers'), 'buyer', 'customer');
    }

    public function transformResponse(array $document, ResponseContext $context): array
    {
        return $this->renameRelationship($this->renameType($document, 'customers', 'clients'), 'customer', 'buyer');
    }
}
