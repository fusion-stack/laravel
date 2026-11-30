<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Console;

use FusionStack\Laravel\Auth\ApiKey;
use FusionStack\Laravel\Versioning\ApiVersion;
use FusionStack\Laravel\Versioning\VersionRegistry;
use FusionStack\Laravel\Versioning\VersionUsage;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\Date;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'api:version:usage')]
final class VersionUsageCommand extends Command
{
    protected $signature = 'api:version:usage
        {version? : Only this version, such as 2026-06-01}
        {--days=30 : How many days back to look, today included}';

    protected $description = 'Show which clients used which API versions recently';

    public function handle(VersionRegistry $registry, ConnectionResolverInterface $db): int
    {
        $days = max(1, (int) $this->option('days'));
        $query = $db->connection()->table(VersionUsage::TABLE)
            ->selectRaw('version, client_id, max(date) as last_seen, count(*) as days')
            ->where('date', '>=', Date::now('UTC')->subDays($days - 1)->toDateString())
            ->groupBy('version', 'client_id')
            ->orderBy('version')
            ->orderByDesc('last_seen')
            ->orderBy('client_id');

        $argument = $this->argument('version');

        if (is_string($argument)) {
            $parsed = ApiVersion::parse($argument);
            $version = $parsed === null ? null : $registry->findByDate($parsed->date);

            if ($version === null) {
                $this->components->error("[{$argument}] is not a version of this API.");

                return self::FAILURE;
            }

            $query->where('version', (string) $version);
        }

        $rows = $query->get();

        if ($rows->isEmpty()) {
            $this->components->info('No client used '.(is_string($argument) ? "version {$argument}" : 'the API')." in the last {$days} days.");

            return self::SUCCESS;
        }

        // Name API keys, so their owners can be told to upgrade.
        $keyIds = $rows->pluck('client_id')->filter(fn (mixed $id): bool => is_string($id) && str_starts_with($id, 'api_key:'))
            ->map(fn (string $id): string => substr($id, 8));
        $keyNames = ApiKey::query()->whereKey($keyIds->all())->pluck('name', 'id');

        $this->table(['Version', 'Status', 'Client', 'Last used', 'Days used'], $rows->map(function (object $row) use ($registry, $keyNames): array {
            /** @var object{version: string, client_id: string, last_seen: string, days: int|string} $row */
            $parsed = ApiVersion::parse($row->version);
            $version = $parsed === null ? null : $registry->findByDate($parsed->date);
            $name = str_starts_with($row->client_id, 'api_key:') ? $keyNames->get(substr($row->client_id, 8)) : null;

            return [
                $row->version,
                $version === null ? 'unknown' : $registry->status($version),
                $row->client_id.(is_string($name) ? " ({$name})" : ''),
                $row->last_seen,
                (string) $row->days,
            ];
        })->all());

        return self::SUCCESS;
    }
}
