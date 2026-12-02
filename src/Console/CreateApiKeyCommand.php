<?php

namespace FusionStack\Laravel\Console;

use FusionStack\Laravel\Auth\ApiKey;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'api:key:create')]
final class CreateApiKeyCommand extends Command
{
    /** A century: longer than any key should live, and short of dates that overflow. */
    private const int MAX_DAYS = 36500;

    protected $signature = 'api:key:create
        {name : What the key is for, such as "Billing service"}
        {--scope=* : A scope to grant; repeat for several, or * for every scope}
        {--pin= : The version to pin the key to. Defaults to the latest version}
        {--expires-in= : Days until the key stops working. Without it, the key never expires}
        {--test : Create an fs_test_ key, which production turns away}';

    protected $description = 'Create an API key and show it once';

    public function handle(): int
    {
        /** @var list<string> $scopes */
        $scopes = $this->option('scope');
        $pin = $this->option('pin');
        $days = $this->option('expires-in');

        if ($days !== null && ! (ctype_digit($days) && (int) $days >= 1 && (int) $days <= self::MAX_DAYS)) {
            $this->components->error('--expires-in takes a number of days from 1 to '.self::MAX_DAYS.'.');

            return self::FAILURE;
        }

        [$key, $plain] = ApiKey::issue(
            (string) $this->argument('name'),
            $scopes,
            is_string($pin) ? $pin : null,
            (bool) $this->option('test'),
            expiresAt: $days === null ? null : now()->addDays((int) $days),
        );

        $this->components->info("Created API key {$key->id}. Copy it now: it is not stored and cannot be shown again.");
        $this->line("  {$plain}");
        $this->newLine();
        $this->components->twoColumnDetail('Scopes', $scopes === [] ? 'none' : implode(', ', $scopes));
        $this->components->twoColumnDetail('Pinned version', $key->version ?? 'the default version');

        if ($key->expires_at !== null) {
            $this->components->twoColumnDetail('Expires', $key->expires_at->copy()->utc()->format('Y-m-d H:i').' UTC');
        }

        return self::SUCCESS;
    }
}
