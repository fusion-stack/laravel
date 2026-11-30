<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Console;

use FusionStack\Laravel\Auth\ApiKey;
use FusionStack\Laravel\Versioning\ApiVersion;
use FusionStack\Laravel\Versioning\VersionRegistry;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'api:key:pin')]
final class PinApiKeyCommand extends Command
{
    protected $signature = 'api:key:pin
        {key : The API key ID}
        {version? : The version to pin it to. Defaults to the latest version}';

    protected $description = 'Change the API version a key is pinned to, such as when its owner upgrades';

    public function handle(VersionRegistry $registry): int
    {
        $key = ApiKey::query()->find($this->argument('key'));

        if (! $key instanceof ApiKey) {
            $this->components->error("There is no API key [{$this->argument('key')}].");

            return self::FAILURE;
        }

        $argument = $this->argument('version');
        $parsed = is_string($argument) ? ApiVersion::parse($argument) : $registry->latest;
        $version = $parsed === null ? null : $registry->find($parsed);

        if ($version === null || $registry->isRetired($version)) {
            $this->components->error("[{$argument}] is not a released, unretired version. Run api:version:list to see them.");

            return self::FAILURE;
        }

        $previous = $key->version ?? 'the default version';
        $key->pinTo((string) $version);
        $this->components->info("API key {$key->id} ({$key->name}) moved from {$previous} to {$version}.");

        return self::SUCCESS;
    }
}
