<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Console;

use FusionStack\Laravel\Versioning\ApiVersion;
use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'api:version:release')]
final class ReleaseVersionCommand extends Command
{
    protected $signature = 'api:version:release
        {version : The new latest version, such as 2027-01-15 or 2027-01-15.atlas}';

    protected $description = 'Make a version the latest one in config/api.php';

    public function handle(): int
    {
        $requested = ApiVersion::parse($this->argument('version'));

        if ($requested === null) {
            $this->components->error('The version must look like 2027-01-15 or 2027-01-15.atlas.');

            return self::FAILURE;
        }

        try {
            $config = new ConfigFile($this->laravel->configPath('api.php'));
            $previous = $config->get('latest');

            if ($previous !== null && $requested->date <= ApiVersion::fromString($previous)->date) {
                throw new RuntimeException("{$requested} is not newer than the latest version, {$previous}.");
            }

            // A version registered under `changes` keeps its release name when released by date.
            $registered = $previous === null ? null : $config->registry()->findByDate($requested->date);
            $version = $requested->name === null && $registered !== null ? $registered : $requested;

            // Clients without an Api-Version header follow `default`, which falls back to `latest`.
            // Pin it to the old latest so releasing does not move them onto the new version.
            if ($previous !== null && $config->get('default') === null) {
                $config->set('default', $previous);
                $this->components->info("Set the default version to {$previous}, so clients without an Api-Version header keep their current behaviour.");
            }

            $config->set('latest', (string) $version);
            $config->save();
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Released {$version} as the latest version.");

        return self::SUCCESS;
    }
}
