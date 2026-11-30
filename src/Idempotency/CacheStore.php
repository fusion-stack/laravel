<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Idempotency;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use InvalidArgumentException;

/**
 * Keeps idempotency keys in a Laravel cache store that supports atomic locks. Responses are
 * stored as plain arrays, so no classes need to be allowed for unserialising.
 */
final readonly class CacheStore implements IdempotencyStore
{
    public function __construct(private Repository $cache) {}

    public function lock(string $key, int $seconds): ?Lock
    {
        $store = $this->cache->getStore();

        if (! $store instanceof LockProvider) {
            throw new InvalidArgumentException('Idempotency needs a cache store with atomic locks, such as redis, database or file. Set api.idempotency.store.');
        }

        $lock = $store->lock("fusion-stack:idempotency-lock:{$key}", $seconds);

        return $lock->get() ? $lock : null;
    }

    public function get(string $key): ?StoredResponse
    {
        $stored = $this->cache->get("fusion-stack:idempotency:{$key}");

        if (! is_array($stored)) {
            return null;
        }

        /** @var array{fingerprint: string, status: int, headers: array<string, list<string|null>>, body: string} $stored */
        return new StoredResponse($stored['fingerprint'], $stored['status'], $stored['headers'], $stored['body']);
    }

    public function put(string $key, StoredResponse $response, int $ttl): void
    {
        $this->cache->put("fusion-stack:idempotency:{$key}", [
            'fingerprint' => $response->fingerprint,
            'status' => $response->status,
            'headers' => $response->headers,
            'body' => $response->body,
        ], $ttl);
    }
}
