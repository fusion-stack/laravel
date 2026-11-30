<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Caching;

use Attribute;
use InvalidArgumentException;

/**
 * The Cache-Control header for a controller's, or one action's, successful GET responses,
 * replacing `api.http_cache.cache_control` and any `cache-control:` route middleware. An
 * action's attribute wins over its class's.
 *
 *     #[CacheControl(maxAge: 60, private: true)]
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class CacheControl
{
    public function __construct(
        public ?int $maxAge = null,
        public bool $private = false,
        public bool $public = false,
        public ?int $sMaxAge = null,
        public bool $noCache = false,
        public bool $noStore = false,
        public bool $mustRevalidate = false,
        public ?int $staleWhileRevalidate = null,
        public bool $immutable = false,
    ) {
        if ($public && $private) {
            throw new InvalidArgumentException('A response cannot be both public and private.');
        }
    }

    public function header(): string
    {
        return implode(', ', array_filter([
            $this->public ? 'public' : null,
            $this->private ? 'private' : null,
            $this->noCache ? 'no-cache' : null,
            $this->noStore ? 'no-store' : null,
            $this->maxAge === null ? null : "max-age={$this->maxAge}",
            $this->sMaxAge === null ? null : "s-maxage={$this->sMaxAge}",
            $this->staleWhileRevalidate === null ? null : "stale-while-revalidate={$this->staleWhileRevalidate}",
            $this->mustRevalidate ? 'must-revalidate' : null,
            $this->immutable ? 'immutable' : null,
        ]));
    }
}
