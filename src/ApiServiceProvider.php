<?php

declare(strict_types=1);

namespace FusionStack\Laravel;

use FusionStack\Laravel\Auth\ApiKey;
use FusionStack\Laravel\Caching\CacheDriver;
use FusionStack\Laravel\Caching\ResponseCacheDriver;
use FusionStack\Laravel\Console\ChangelogCommand;
use FusionStack\Laravel\Console\CreateApiKeyCommand;
use FusionStack\Laravel\Console\CreateWebhookEndpointCommand;
use FusionStack\Laravel\Console\InstallCommand;
use FusionStack\Laravel\Console\LintDocsCommand;
use FusionStack\Laravel\Console\ListVersionsCommand;
use FusionStack\Laravel\Console\MakeVersionChangeCommand;
use FusionStack\Laravel\Console\OpenApiCommand;
use FusionStack\Laravel\Console\PinApiKeyCommand;
use FusionStack\Laravel\Console\ReleaseVersionCommand;
use FusionStack\Laravel\Console\VersionUsageCommand;
use FusionStack\Laravel\Errors\ExceptionRenderer;
use FusionStack\Laravel\Http\Middleware\AuthorizeScopes;
use FusionStack\Laravel\Http\Middleware\Deprecation;
use FusionStack\Laravel\Http\Middleware\DispatchLegacyController;
use FusionStack\Laravel\Http\Middleware\EnsureRouteInVersion;
use FusionStack\Laravel\Http\Middleware\HttpCache;
use FusionStack\Laravel\Http\Middleware\Idempotency;
use FusionStack\Laravel\Http\Middleware\RateLimit;
use FusionStack\Laravel\Http\Middleware\RequestId;
use FusionStack\Laravel\Http\Middleware\ResolveClient;
use FusionStack\Laravel\Http\Middleware\ResolveVersion;
use FusionStack\Laravel\Http\Middleware\ResponseCache;
use FusionStack\Laravel\Http\Middleware\SetCacheControl;
use FusionStack\Laravel\Http\Middleware\TransformRequest;
use FusionStack\Laravel\Http\Middleware\TransformResponse;
use FusionStack\Laravel\Idempotency\CacheStore;
use FusionStack\Laravel\Idempotency\IdempotencyStore;
use FusionStack\Laravel\Query\PaginationLinks;
use FusionStack\Laravel\Versioning\VersionRegistry;
use FusionStack\Laravel\Versioning\VersionResolver;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;
use Throwable;

final class ApiServiceProvider extends ServiceProvider
{
    /**
     * The package's middleware pipeline, applied to routes with the `fusion-stack` middleware group.
     * The order is fixed; each step is switched on and off in config.
     */
    public const array MIDDLEWARE = [
        RequestId::class,
        ResolveClient::class,
        ResolveVersion::class,
        Deprecation::class,
        EnsureRouteInVersion::class,
        RateLimit::class,
        AuthorizeScopes::class,
        Idempotency::class,
        TransformRequest::class,
        TransformResponse::class,
        HttpCache::class,
        ResponseCache::class,
        DispatchLegacyController::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/api.php', 'api');

        $this->app->bind(VersionRegistry::class, function (Application $app): VersionRegistry {
            /** @var array<string, mixed> $config */
            $config = $app->make('config')->get('api.versions');

            return VersionRegistry::fromConfig($config);
        });

        $this->app->bind(IdempotencyStore::class, function (Application $app): IdempotencyStore {
            /** @var ?string $store */
            $store = $app->make('config')->get('api.idempotency.store');

            return new CacheStore($app->make('cache')->store($store));
        });

        $this->app->bind(ResponseCacheDriver::class, function (Application $app): ResponseCacheDriver {
            /** @var ?string $store */
            $store = $app->make('config')->get('api.response_cache.store');

            return new CacheDriver($app->make('cache')->store($store));
        });

        $this->app->bind(VersionResolver::class, function (Application $app): VersionResolver {
            /** @var ?string $upgradeGuideUrl */
            $upgradeGuideUrl = $app->make('config')->get('api.versions.upgrade_guide_url');

            return new VersionResolver($app->make(VersionRegistry::class), $upgradeGuideUrl);
        });
    }

    public function boot(Router $router): void
    {
        $router->middlewareGroup('fusion-stack', self::MIDDLEWARE);
        // `scope:orders:write` for routes without a controller to put #[RequiresScope] on.
        $router->aliasMiddleware('scope', AuthorizeScopes::class);
        // `cache-control:public,max-age=60` for a route or group's successful GET responses.
        $router->aliasMiddleware('cache-control', SetCacheControl::class);

        // The built-in api_key guard, unless the application defines its own.
        Auth::viaRequest('fusion-stack-api-key', function (Request $request): ?ApiKey {
            $token = $request->bearerToken();

            return $token === null ? null : ApiKey::findByToken($token)?->touchLastUsed();
        });

        if ($this->app->make('config')->get('auth.guards.api_key') === null) {
            $this->app->make('config')->set('auth.guards.api_key', ['driver' => 'fusion-stack-api-key']);
        }

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations' => $this->app->databasePath('migrations')], 'fusion-stack-migrations');

        // Laravel sorts route middleware by its priority list, which would otherwise pull
        // middleware listed with the group, such as auth:sanctum or SubstituteBindings, around
        // these steps. Listing them keeps their order: the request ID first, authentication
        // before idempotency (keys are scoped to the user), and legacy controllers after
        // bindings and authorisation, just before the controller.
        $kernel = $this->app->make(HttpKernel::class);

        // Testbench's kernel extends Laravel's, so static analysis sees this as always true.
        /** @phpstan-ignore instanceof.alwaysTrue */
        if ($kernel instanceof Kernel) {
            $kernel->addToMiddlewarePriorityBefore([AuthenticatesRequests::class, Authenticate::class], RequestId::class);
            $previous = [AuthenticatesRequests::class, Authenticate::class];

            foreach ([ResolveClient::class, ResolveVersion::class, Deprecation::class, EnsureRouteInVersion::class, RateLimit::class, AuthorizeScopes::class, Idempotency::class, TransformRequest::class, TransformResponse::class, HttpCache::class] as $middleware) {
                $kernel->addToMiddlewarePriorityAfter($previous, $middleware);
                $previous = $middleware;
            }

            // After bindings and route authorisation (can:), which Laravel lists, so a cached
            // response is never served to a caller those would turn away.
            $kernel->appendToMiddlewarePriority(ResponseCache::class);
            $kernel->appendToMiddlewarePriority(DispatchLegacyController::class);
        }

        // JSON:API page links for collections paginated by ApiQuery. Laravel calls this hook on
        // resource collections; other paginators keep Laravel's default pagination information.
        ResourceCollection::macro('paginationInformation', function (Request $request, array $paginated, array $default): array {
            return PaginationLinks::for($this, $request) ?? $default;
        });

        $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler): void {
            if ($handler instanceof Handler) {
                $handler->renderable(
                    fn (Throwable $e, Request $request) => Container::getInstance()->make(ExceptionRenderer::class)->render($e, $request),
                );
            }
        });

        $this->loadRoutesFrom(__DIR__.'/../routes/docs.php');

        if ($this->app->runningInConsole()) {
            $this->commands([
                ChangelogCommand::class,
                CreateApiKeyCommand::class,
                CreateWebhookEndpointCommand::class,
                InstallCommand::class,
                LintDocsCommand::class,
                ListVersionsCommand::class,
                OpenApiCommand::class,
                PinApiKeyCommand::class,
                VersionUsageCommand::class,
                MakeVersionChangeCommand::class,
                ReleaseVersionCommand::class,
            ]);

            $this->publishes([
                __DIR__.'/../config/api.php' => $this->app->configPath('api.php'),
            ], 'fusion-stack-config');
        }
    }
}
