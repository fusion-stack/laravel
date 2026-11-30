<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Http\Middleware;

use Closure;
use FusionStack\Laravel\Versioning\LegacyAction;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

/**
 * Calls the frozen legacy action EnsureRouteInVersion picked, instead of the route's own action.
 * Runs last, so the request and response transforms still wrap it.
 */
final readonly class DispatchLegacyController
{
    public function __construct(private Container $container) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $legacy = $request->attributes->get(LegacyAction::class);
        $route = $request->route();

        if (! $legacy instanceof LegacyAction || ! $route instanceof Route) {
            return $next($request);
        }

        $result = $route->controllerDispatcher()->dispatch($route, $this->container->make($legacy->controller), $legacy->method);

        return Router::toResponse($request, $result);
    }
}
