<?php

namespace FusionStack\Laravel\Caching;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Str;

/**
 * Keeps responses in a Laravel cache store. Tags work on every store: each tag has a random
 * generation that is part of its entries' keys, so flushing a tag gives it a new generation and
 * its old entries are never read again; they expire with their TTL. A generation the cache
 * evicted is replaced with a new one, which drops its entries rather than reviving stale ones.
 */
final readonly class CacheDriver implements ResponseCacheDriver
{
    private const string PREFIX = 'fusion-stack:response-cache:';

    public function __construct(private Repository $cache) {}

    public function get(string $key, array $tags): ?CachedResponse
    {
        $stored = $this->cache->get($this->entryKey($key, $tags));

        if (! is_array($stored)) {
            return null;
        }

        /** @var array{status: int, headers: array<string, list<string|null>>, body: string, json: bool} $stored */
        return new CachedResponse($stored['status'], $stored['headers'], $stored['body'], $stored['json']);
    }

    public function put(string $key, array $tags, CachedResponse $response, int $ttl): void
    {
        $this->cache->put($this->entryKey($key, $tags), [
            'status' => $response->status,
            'headers' => $response->headers,
            'body' => $response->body,
            'json' => $response->json,
        ], $ttl);
    }

    public function flush(array $tags): void
    {
        foreach (array_unique($tags) as $tag) {
            $this->cache->forever(self::PREFIX.'tag:'.$tag, Str::random(16));
        }
    }

    /**
     * @param  list<string>  $tags
     */
    private function entryKey(string $key, array $tags): string
    {
        $tags = array_values(array_unique($tags));
        sort($tags);
        $generations = [];

        foreach ($tags as $tag) {
            $tagKey = self::PREFIX.'tag:'.$tag;
            $generation = $this->cache->get($tagKey);

            if (! is_string($generation)) {
                $this->cache->add($tagKey, Str::random(16), null);
                $generation = $this->cache->get($tagKey);
            }

            $generations[$tag] = is_string($generation) ? $generation : '';
        }

        // A tag may hold a route parameter, which need not be UTF-8. See CacheKey::__toString().
        return self::PREFIX.hash('xxh128', $key."\n".json_encode($generations, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }
}
