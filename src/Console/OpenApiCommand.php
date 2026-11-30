<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Console;

use FusionStack\Laravel\OpenApi\Generator;
use FusionStack\Laravel\Versioning\ApiVersion;
use FusionStack\Laravel\Versioning\VersionRegistry;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'api:openapi')]
final class OpenApiCommand extends Command
{
    // Not --version: the console reserves it to print the framework's version.
    protected $signature = 'api:openapi
        {--api-version= : The API version to describe, such as 2026-06-01. Defaults to the latest}
        {--output= : Write the document to this file instead of printing it}';

    protected $description = 'Generate an OpenAPI 3.1 document of the API as one version sees it';

    public function handle(Generator $generator): int
    {
        $version = null;

        if ($this->laravel->make('config')->get('api.versions.enabled')) {
            $registry = $this->laravel->make(VersionRegistry::class);
            $requested = $this->option('api-version');
            $parsed = is_string($requested) ? ApiVersion::parse($requested) : null;
            $version = $requested === null ? $registry->latest : ($parsed === null ? null : $registry->find($parsed));

            if ($version === null) {
                $this->components->error("Unknown API version [{$requested}]. Run api:version:list to see the versions.");

                return self::FAILURE;
            }
        }

        $json = json_encode($generator->generate($version), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $output = $this->option('output');

        if (is_string($output)) {
            file_put_contents($output, $json."\n");
            $this->components->info("Wrote the OpenAPI document for {$this->describe($version)} to [{$output}].");

            return self::SUCCESS;
        }

        $this->output->writeln($json, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }

    private function describe(?ApiVersion $version): string
    {
        return $version === null ? 'the API' : "version {$version}";
    }
}
