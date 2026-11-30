<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Caching;

use Attribute;

/**
 * Cache a controller action's successful GET responses on the server, in the latest version's
 * shape, so one entry serves every pinned version. Entries are kept per client unless $shared,
 * and are dropped when any of their tags is flushed, such as by a model using
 * FlushesResponseCache. `{name}` in a tag is replaced with the route parameter, such as
 * `orders:{order}` becoming `orders:42`.
 *
 *     #[CacheResponse(ttl: 60, tags: ['orders:{order}', 'customers'])]
 *
 * A cache hit skips the controller: checks made inside it, such as policies or ApiQuery::scope(),
 * do not run. Use $shared only for data every caller may see.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class CacheResponse
{
    /**
     * @param  int  $ttl  Seconds.
     * @param  list<string>  $tags
     */
    public function __construct(
        public int $ttl = 60,
        public array $tags = [],
        public bool $shared = false,
    ) {}
}
