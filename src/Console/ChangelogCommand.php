<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Console;

use FusionStack\Laravel\OpenApi\Changelog;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'api:changelog')]
final class ChangelogCommand extends Command
{
    protected $signature = 'api:changelog
        {--output= : Write the changelog to this file instead of printing it}
        {--unreleased : Include versions newer than the latest}';

    protected $description = 'Generate a Markdown changelog of the API versions from their version changes';

    public function handle(): int
    {
        if ($this->laravel->make('config')->get('api.versions.latest') === null) {
            $this->components->info('Versioning has no versions yet. Set api.versions.latest in config/api.php.');

            return self::SUCCESS;
        }

        $markdown = $this->laravel->make(Changelog::class)->markdown((bool) $this->option('unreleased'));
        $output = $this->option('output');

        if (is_string($output)) {
            file_put_contents($output, $markdown);
            $this->components->info("Wrote the changelog to [{$output}].");

            return self::SUCCESS;
        }

        $this->output->write($markdown, false, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
