<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Tests\Fixtures;

use FusionStack\Laravel\Versioning\RequestContext;
use FusionStack\Laravel\Versioning\ResponseContext;
use FusionStack\Laravel\Versioning\VersionChange;

final class RenameFullNameToDisplayName extends VersionChange
{
    public string $description = 'customer.full_name renamed to customer.display_name';

    public array $resources = ['customers'];

    public function transformRequest(array $payload, RequestContext $context): array
    {
        return $this->renameAttribute($payload, 'full_name', 'display_name');
    }

    public function transformResponse(array $document, ResponseContext $context): array
    {
        return $this->renameAttribute($document, 'display_name', 'full_name');
    }
}
