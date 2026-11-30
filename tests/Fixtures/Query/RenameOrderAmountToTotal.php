<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Tests\Fixtures\Query;

use FusionStack\Laravel\Versioning\RequestContext;
use FusionStack\Laravel\Versioning\ResponseContext;
use FusionStack\Laravel\Versioning\VersionChange;

final class RenameOrderAmountToTotal extends VersionChange
{
    public array $resources = ['orders'];

    public function transformRequest(array $payload, RequestContext $context): array
    {
        return $this->renameAttribute($payload, 'amount', 'total');
    }

    public function transformResponse(array $document, ResponseContext $context): array
    {
        return $this->renameAttribute($document, 'total', 'amount');
    }
}
