<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Console;

use FusionStack\Laravel\OpenApi\Generator;
use FusionStack\Laravel\Versioning\VersionRegistry;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'api:docs:lint')]
final class LintDocsCommand extends Command
{
    private const array FIXES = [
        'endpoint' => '#[Endpoint] with a summary',
        'error code' => '#[Description] on the enum case',
        'field' => '#[Describe] or describe()',
        'filter' => '#[Describe] on the query class',
        'scope' => 'a #[RequiresScope] description',
    ];

    protected $signature = 'api:docs:lint
        {--fail : Exit with an error when anything has no description, whatever api.docs.lint says}';

    protected $description = 'List the endpoints, fields, filters, error codes and scopes the API reference has no description for';

    public function handle(Generator $generator): int
    {
        $config = $this->laravel->make('config');
        $version = $config->get('api.versions.enabled') && $config->get('api.versions.latest') !== null
            ? $this->laravel->make(VersionRegistry::class)->latest
            : null;

        $generator->generate($version);
        $gaps = $generator->undocumented();

        if ($gaps === []) {
            $this->components->info('Everything in the API reference has a description.');

            return self::SUCCESS;
        }

        $this->table(
            ['Kind', 'No description', 'Where', 'Add'],
            array_map(fn (array $gap): array => [$gap['kind'], $gap['item'], $gap['location'], self::FIXES[$gap['kind']] ?? ''], $gaps),
        );

        $count = count($gaps);
        $message = ($count === 1 ? '1 item has' : "{$count} items have").' no description.';

        if ($this->option('fail') || $config->get('api.docs.lint') === 'fail') {
            $this->components->error($message);

            return self::FAILURE;
        }

        $this->components->warn($message.' Run with --fail, or set api.docs.lint to fail, to fail CI.');

        return self::SUCCESS;
    }
}
