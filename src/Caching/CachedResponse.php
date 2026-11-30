<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Caching;

/**
 * A response kept by the response cache.
 */
final readonly class CachedResponse
{
    /**
     * @param  array<string, list<string|null>>  $headers
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
        /** Whether it was a JSON response, so version transforms apply to it again on a hit. */
        public bool $json,
    ) {}
}
