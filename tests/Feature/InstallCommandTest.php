<?php

declare(strict_types=1);

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Testing\PendingCommand;

// A fresh Laravel 13 app's bootstrap/app.php.
const DEFAULT_BOOTSTRAP = <<<'PHP'
    <?php

    use Illuminate\Foundation\Application;
    use Illuminate\Foundation\Configuration\Exceptions;
    use Illuminate\Foundation\Configuration\Middleware;

    return Application::configure(basePath: dirname(__DIR__))
        ->withRouting(
            web: __DIR__.'/../routes/web.php',
            commands: __DIR__.'/../routes/console.php',
            health: '/up',
        )
        ->withMiddleware(function (Middleware $middleware): void {
            //
        })
        ->withExceptions(function (Exceptions $exceptions): void {
            //
        })->create();

    PHP;

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/fusion-stack-app-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->root.'/bootstrap');
    File::ensureDirectoryExists($this->root.'/config');
    File::ensureDirectoryExists($this->root.'/routes');
    file_put_contents($this->root.'/bootstrap/app.php', DEFAULT_BOOTSTRAP);
    file_put_contents($this->root.'/composer.json', json_encode(['require' => ['php' => '^8.4', 'laravel/framework' => '^13.0']]));
    $this->app->setBasePath($this->root);
    Process::fake();
});

afterEach(function (): void {
    File::deleteDirectory($this->root);
});

function install(array $options = []): PendingCommand
{
    return test()->artisan('api:install', ['--without-migration-prompt' => true, '--no-interaction' => true, ...$options]);
}

it('sets up a fresh Laravel app', function (): void {
    install()
        ->expectsOutputToContain('served under /api/v1')
        ->assertSuccessful();

    // Errors render as JSON:API only under the API's prefix, so web pages keep Laravel's.
    $config = require $this->root.'/config/api.php';
    $package = require dirname(__DIR__, 2).'/config/api.php';
    expect($config['errors']['paths'])->toBe(['api/*'])
        ->and(array_replace_recursive($config, ['errors' => ['paths' => ['*']]]))->toBe($package)
        ->and($config['versions']['enabled'])->toBeFalse();

    expect(file_get_contents($this->root.'/routes/api.php'))->toContain("Route::prefix('v1')->middleware('fusion-stack')");

    expect(file_get_contents($this->root.'/bootstrap/app.php'))->toBe(str_replace(
        "web: __DIR__.'/../routes/web.php',\n",
        "web: __DIR__.'/../routes/web.php',\n        api: __DIR__.'/../routes/api.php',\n",
        DEFAULT_BOOTSTRAP,
    ));

    Process::assertNothingRan();
});

it('leaves existing files alone when run again', function (): void {
    install()->assertSuccessful();
    $files = collect(['config/api.php', 'routes/api.php', 'bootstrap/app.php'])
        ->mapWithKeys(fn (string $file): array => [$file => file_get_contents("{$this->root}/{$file}")]);

    install()
        ->expectsOutputToContain('API routes already registered')
        ->assertSuccessful();

    foreach ($files as $file => $contents) {
        expect(file_get_contents("{$this->root}/{$file}"))->toBe($contents);
    }
});

it('points an existing routes file at the middleware, and replaces it with --force', function (): void {
    file_put_contents($this->root.'/routes/api.php', "<?php\n\nRoute::get('user', fn () => 'mine');\n");
    file_put_contents($this->root.'/config/api.php', "<?php\n\nreturn ['custom' => true];\n");

    install()
        ->expectsOutputToContain('routes/api.php does not use the fusion-stack middleware')
        ->assertSuccessful();

    expect(file_get_contents($this->root.'/routes/api.php'))->toContain("'mine'")
        ->and(require $this->root.'/config/api.php')->toBe(['custom' => true]);

    install(['--force' => true])->assertSuccessful();

    expect(file_get_contents($this->root.'/routes/api.php'))->toContain("middleware('fusion-stack')")
        ->and((require $this->root.'/config/api.php')['errors']['paths'])->toBe(['api/*']);
});

it('follows a custom API prefix', function (string $prefix, array $paths, string $base): void {
    file_put_contents($this->root.'/bootstrap/app.php', str_replace("health: '/up',", "health: '/up',\n        apiPrefix: '{$prefix}',", DEFAULT_BOOTSTRAP));

    install()->expectsOutputToContain("served under {$base}")->assertSuccessful();

    expect((require $this->root.'/config/api.php')['errors']['paths'])->toBe($paths);
})->with([
    'another prefix' => ['rest', ['rest/*'], '/rest/v1'],
    'no prefix, as on an API subdomain' => ['', ['*'], '/v1'],
]);

it('uncomments an api: line, and warns when withRouting() is not recognised', function (): void {
    file_put_contents($this->root.'/bootstrap/app.php', str_replace("web: __DIR__.'/../routes/web.php',", "web: __DIR__.'/../routes/web.php',\n        // api: __DIR__.'/../routes/api.php',", DEFAULT_BOOTSTRAP));
    install()->assertSuccessful();
    expect(file_get_contents($this->root.'/bootstrap/app.php'))
        ->toContain("        api: __DIR__.'/../routes/api.php',")
        ->not->toContain('// api:');

    $custom = "<?php\n\nreturn require __DIR__.'/custom.php';\n";
    file_put_contents($this->root.'/bootstrap/app.php', $custom);
    install()->expectsOutputToContain('Register routes/api.php yourself')->assertSuccessful();
    expect(file_get_contents($this->root.'/bootstrap/app.php'))->toBe($custom);
});

it('offers to run the migrations', function (): void {
    $this->artisan('api:install')
        ->expectsConfirmation('Run the migrations for API keys, version usage and webhooks now?', 'no')
        ->expectsConfirmation('Install the MCP server, so AI clients can use the endpoints you choose?', 'no')
        ->assertSuccessful();

    Process::assertNothingRan();
});

it('installs the MCP server with --mcp', function (): void {
    install(['--mcp' => true])
        ->expectsOutputToContain('Mark endpoints with #[McpTool]')
        ->assertSuccessful();

    Process::assertRan(fn (PendingProcess $process): bool => $process->command === ['composer', 'require', 'fusion-stack/mcp']
        && $process->path === $this->root);
});

it('fails when Composer cannot install the MCP server', function (): void {
    Process::fake(['*' => Process::result(exitCode: 1)]);

    install(['--mcp' => true])
        ->expectsOutputToContain('composer require fusion-stack/mcp')
        ->assertFailed();
});

it('does not reinstall an MCP server the app already requires', function (): void {
    file_put_contents($this->root.'/composer.json', json_encode(['require' => ['fusion-stack/mcp' => '^0.1']]));

    install(['--mcp' => true])->assertSuccessful();

    Process::assertNothingRan();
});
