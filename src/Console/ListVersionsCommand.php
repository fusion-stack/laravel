<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Console;

use FusionStack\Laravel\Versioning\VersionRegistry;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'api:version:list')]
final class ListVersionsCommand extends Command
{
    protected $signature = 'api:version:list';

    protected $description = 'List the API versions and the breaking changes each one introduced';

    public function handle(): int
    {
        if ($this->laravel->make('config')->get('api.versions.latest') === null) {
            $this->components->info('Versioning has no versions yet. Set api.versions.latest in config/api.php.');

            return self::SUCCESS;
        }

        $registry = $this->laravel->make(VersionRegistry::class);

        if (! $this->laravel->make('config')->get('api.versions.enabled')) {
            $this->components->warn('Versioning is off (api.versions.enabled), so every request gets the latest version.');
        }

        $rows = [];

        foreach ($registry->history() as ['version' => $version, 'changes' => $changes]) {
            $status = array_filter([
                $registry->isUnreleased($version) ? 'unreleased' : null,
                $version == $registry->latest ? 'latest' : null,
                $version == $registry->default ? 'default' : null,
                $registry->isRetired($version) ? 'retired' : null,
            ]);

            $descriptions = array_map(function (string $class): string {
                $description = (new $class)->description;

                return '• '.($description === '' ? class_basename($class) : $description);
            }, $changes);

            $rows[] = [(string) $version, implode(', ', $status), count($changes), implode("\n", $descriptions)];
        }

        $this->table(['Version', 'Status', 'Changes', 'Description'], $rows);

        return self::SUCCESS;
    }
}
