<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Caching;

/**
 * Where the response cache keeps responses. Bind your own implementation to use other storage.
 */
interface ResponseCacheDriver
{
    /**
     * @param  list<string>  $tags
     */
    public function get(string $key, array $tags): ?CachedResponse;

    /**
     * @param  list<string>  $tags
     */
    public function put(string $key, array $tags, CachedResponse $response, int $ttl): void;

    /**
     * Drop every entry stored with any of the tags.
     *
     * @param  list<string>  $tags
     */
    public function flush(array $tags): void;
}
