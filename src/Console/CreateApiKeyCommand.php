<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Console;

use FusionStack\Laravel\Auth\ApiKey;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'api:key:create')]
final class CreateApiKeyCommand extends Command
{
    protected $signature = 'api:key:create
        {name : What the key is for, such as "Billing service"}
        {--scope=* : A scope to grant; repeat for several, or * for every scope}
        {--pin= : The version to pin the key to. Defaults to the latest version}
        {--test : Create an fs_test_ key}';

    protected $description = 'Create an API key and show it once';

    public function handle(): int
    {
        /** @var list<string> $scopes */
        $scopes = $this->option('scope');
        $pin = $this->option('pin');

        [$key, $plain] = ApiKey::issue((string) $this->argument('name'), $scopes, is_string($pin) ? $pin : null, (bool) $this->option('test'));

        $this->components->info("Created API key {$key->id}. Copy it now: it is not stored and cannot be shown again.");
        $this->line("  {$plain}");
        $this->newLine();
        $this->components->twoColumnDetail('Scopes', $scopes === [] ? 'none' : implode(', ', $scopes));
        $this->components->twoColumnDetail('Pinned version', $key->version ?? 'the default version');

        return self::SUCCESS;
    }
}
