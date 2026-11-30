<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Idempotency;

use Illuminate\Contracts\Cache\Lock;

/**
 * Where idempotency keys are locked and their responses kept. Bind your own implementation
 * to use something other than the cache.
 */
interface IdempotencyStore
{
    /**
     * Acquire the key's lock without waiting, or null when another request holds it.
     */
    public function lock(string $key, int $seconds): ?Lock;

    /** @phpstan-impure */
    public function get(string $key): ?StoredResponse;

    public function put(string $key, StoredResponse $response, int $ttl): void;
}
