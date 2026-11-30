<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Tests\Fixtures;

use FusionStack\Laravel\Versioning\VersionChange;

/** Exposes the protected helpers so tests can call them directly. */
final class HelperChange extends VersionChange
{
    /** @param list<string> $resources */
    public function __construct(array $resources = ['customers'])
    {
        $this->resources = $resources;
    }

    /** @param array<int, mixed> $arguments */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->{$method}(...$arguments);
    }
}
