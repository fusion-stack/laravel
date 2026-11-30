<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Versioning;

use FusionStack\Laravel\Auth\ApiClient;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Date;

/**
 * Tracks which clients use which versions, one row per client, version and day (UTC), so
 * `api:version:usage` can show who still uses a version before it is retired. A cache entry
 * makes every request after a client's first of the day cost one cache lookup.
 */
final readonly class VersionUsage
{
    public const string TABLE = 'api_version_usage';

    public function __construct(
        private Repository $cache,
        private Dispatcher $bus,
    ) {}

    public function record(ApiClient $client, ApiVersion $version): void
    {
        $now = Date::now('UTC');
        $day = $now->toDateString();
        $key = 'fusion-stack:version-usage:'.$day.':'.hash('sha256', $client->id."\n".$version);

        if ($this->cache->add($key, true, $now->copy()->endOfDay()->addSecond())) {
            $this->bus->dispatch(new RecordVersionUsage($client->id, (string) $version, $day));
        }
    }
}
