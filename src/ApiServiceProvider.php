<?php

declare(strict_types=1);

namespace FusionStack\Laravel;

use FusionStack\Laravel\Console\ListVersionsCommand;
use FusionStack\Laravel\Console\MakeVersionChangeCommand;
use FusionStack\Laravel\Console\ReleaseVersionCommand;
use FusionStack\Laravel\Errors\ExceptionRenderer;
use FusionStack\Laravel\Http\Middleware\DispatchLegacyController;
use FusionStack\Laravel\Http\Middleware\EnsureRouteInVersion;
use FusionStack\Laravel\Http\Middleware\RequestId;
use FusionStack\Laravel\Http\Middleware\ResolveVersion;
use FusionStack\Laravel\Http\Middleware\TransformRequest;
use FusionStack\Laravel\Http\Middleware\TransformResponse;
use FusionStack\Laravel\Query\PaginationLinks;
use FusionStack\Laravel\Versioning\VersionRegistry;
use FusionStack\Laravel\Versioning\VersionResolver;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Routing\Router;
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
        ResolveVersion::class,
        EnsureRouteInVersion::class,
        TransformRequest::class,
        TransformResponse::class,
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

        $this->app->bind(VersionResolver::class, function (Application $app): VersionResolver {
            /** @var ?string $upgradeGuideUrl */
            $upgradeGuideUrl = $app->make('config')->get('api.versions.upgrade_guide_url');

            return new VersionResolver($app->make(VersionRegistry::class), $upgradeGuideUrl);
        });
    }

    public function boot(Router $router): void
    {
        $router->middlewareGroup('fusion-stack', self::MIDDLEWARE);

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

        if ($this->app->runningInConsole()) {
            $this->commands([
                ListVersionsCommand::class,
                MakeVersionChangeCommand::class,
                ReleaseVersionCommand::class,
            ]);

            $this->publishes([
                __DIR__.'/../config/api.php' => $this->app->configPath('api.php'),
            ], 'fusion-stack-config');
        }
    }
}
