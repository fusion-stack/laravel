<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Sets up Fusion Stack in an existing Laravel app, as the starter kit does for a new one:
 * publishes config/api.php, creates routes/api.php with a /v1 group in the fusion-stack
 * middleware and registers it in bootstrap/app.php. Files that already exist are left alone
 * unless --force is passed, so running it twice is safe.
 */
#[AsCommand(name: 'api:install')]
final class InstallCommand extends Command
{
    private const string MCP_PACKAGE = 'fusion-stack/mcp';

    protected $signature = 'api:install
        {--mcp : Also install the MCP server, fusion-stack/mcp}
        {--force : Overwrite config/api.php and routes/api.php}
        {--without-migration-prompt : Do not offer to run the migrations}';

    protected $description = 'Set up Fusion Stack in this application';

    public function handle(): int
    {
        $prefix = $this->apiPrefix();

        $this->publishConfig($prefix);
        $this->createRoutes();
        $this->registerRoutes();

        if (! $this->option('without-migration-prompt') && $this->confirm('Run the migrations for API keys, version usage and webhooks now?', true)) {
            $this->call('migrate');
        }

        if (! $this->installMcp()) {
            return self::FAILURE;
        }

        $base = $prefix === '' ? '/v1' : "/{$prefix}/v1";
        $url = config('app.url');
        $this->components->info('Fusion Stack is installed. Next steps:');
        $this->components->bulletList([
            "Add your endpoints to routes/api.php. They are served under {$base}.",
            'Create an API key: php artisan api:key:create "My first key"',
            'Read the API reference at '.(is_string($url) ? rtrim($url, '/') : '').'/docs',
            'Turn on date-based versioning when you need it: api.versions.enabled in config/api.php.',
        ]);

        return self::SUCCESS;
    }

    /**
     * Publish config/api.php with errors rendered only under the API's prefix, so the app's web
     * pages keep Laravel's error pages.
     */
    private function publishConfig(string $prefix): void
    {
        $path = $this->laravel->configPath('api.php');

        if (is_file($path) && ! $this->option('force')) {
            $this->components->twoColumnDetail('config/api.php', '<fg=yellow>exists, left unchanged</>');

            return;
        }

        $config = (string) file_get_contents(__DIR__.'/../../config/api.php');

        if ($prefix !== '') {
            $config = str_replace("'paths' => ['*'],", "'paths' => ['{$prefix}/*'],", $config);
        }

        file_put_contents($path, $config);
        $this->components->twoColumnDetail('config/api.php', '<fg=green>published</>');
    }

    private function createRoutes(): void
    {
        $path = $this->laravel->basePath('routes/api.php');

        if (is_file($path) && ! $this->option('force')) {
            if (str_contains((string) file_get_contents($path), 'fusion-stack')) {
                $this->components->twoColumnDetail('routes/api.php', '<fg=yellow>exists, left unchanged</>');
            } else {
                $this->components->twoColumnDetail('routes/api.php', '<fg=yellow>exists, add the fusion-stack middleware</>');
                $this->components->warn("routes/api.php does not use the fusion-stack middleware. Put your API's routes in a group with it:");
                $this->line("  Route::prefix('v1')->middleware('fusion-stack')->group(function (): void { ... });");
                $this->newLine();
            }

            return;
        }

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        copy(__DIR__.'/stubs/api-routes.stub', $path);
        $this->components->twoColumnDetail('routes/api.php', '<fg=green>created</>');
    }

    /**
     * Add routes/api.php to withRouting() in bootstrap/app.php, as Laravel's install:api does.
     */
    private function registerRoutes(): void
    {
        $path = $this->laravel->bootstrapPath('app.php');
        $contents = is_file($path) ? (string) file_get_contents($path) : '';
        $web = "web: __DIR__.'/../routes/web.php',";

        $registered = match (true) {
            preg_match('/^\s*api:\s/m', $contents) === 1 => null,
            str_contains($contents, '// api: ') => str_replace('// api: ', 'api: ', $contents),
            str_contains($contents, $web) => str_replace($web, $web.PHP_EOL."        api: __DIR__.'/../routes/api.php',", $contents),
            default => false,
        };

        if ($registered === null) {
            $this->components->twoColumnDetail('bootstrap/app.php', '<fg=yellow>API routes already registered</>');
        } elseif ($registered === false) {
            $this->components->twoColumnDetail('bootstrap/app.php', '<fg=red>not changed</>');
            $this->components->warn("Register routes/api.php yourself: add api: __DIR__.'/../routes/api.php' to withRouting() in bootstrap/app.php.");
        } else {
            file_put_contents($path, $registered);
            $this->components->twoColumnDetail('bootstrap/app.php', '<fg=green>API routes registered</>');
        }
    }

    /**
     * The prefix of routes/api.php: withRouting()'s apiPrefix, which defaults to `api`.
     */
    private function apiPrefix(): string
    {
        $path = $this->laravel->bootstrapPath('app.php');
        $contents = is_file($path) ? (string) file_get_contents($path) : '';

        return preg_match('/apiPrefix:\s*([\'"])(.*?)\1/', $contents, $match) === 1 ? trim($match[2], '/') : 'api';
    }

    private function installMcp(): bool
    {
        $composer = $this->laravel->basePath('composer.json');
        $manifest = is_file($composer) ? json_decode((string) file_get_contents($composer), true) : null;

        if (is_array($manifest) && is_array($manifest['require'] ?? null) && isset($manifest['require'][self::MCP_PACKAGE])) {
            return true;
        }

        if (! $this->option('mcp') && ! ($this->input->isInteractive() && $this->confirm('Install the MCP server, so AI clients can use the endpoints you choose?', false))) {
            return true;
        }

        $result = Process::path($this->laravel->basePath())
            ->forever()
            ->env(['COMPOSER_MEMORY_LIMIT' => '-1'])
            ->run(['composer', 'require', self::MCP_PACKAGE], function (string $type, string $output): void {
                $this->output->write($output);
            });

        if ($result->failed()) {
            $this->components->error('Could not install '.self::MCP_PACKAGE.'. Run: composer require '.self::MCP_PACKAGE);

            return false;
        }

        $this->components->twoColumnDetail(self::MCP_PACKAGE, '<fg=green>installed</>');
        $this->components->bulletList(['Mark endpoints with #[McpTool] to expose them at /mcp: see php artisan api:mcp:list.']);

        return true;
    }
}
