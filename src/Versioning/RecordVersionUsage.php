<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Versioning;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\Date;

/**
 * Records that a client used a version on a day. Queued, and dispatched at most once per
 * client, version and day.
 */
final readonly class RecordVersionUsage implements ShouldQueue
{
    public function __construct(
        public string $clientId,
        public string $version,
        public string $date,
    ) {}

    public function handle(ConnectionResolverInterface $db): void
    {
        $db->connection()->table(VersionUsage::TABLE)->insertOrIgnore([
            'client_id' => $this->clientId,
            'version' => $this->version,
            'date' => $this->date,
            'created_at' => Date::now(),
        ]);
    }
}
