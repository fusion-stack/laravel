<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Http\Middleware;

use Closure;
use FusionStack\Laravel\Auth\ApiClient;
use FusionStack\Laravel\Auth\RequiresScope;
use FusionStack\Laravel\Errors\ApiErrorCode;
use FusionStack\Laravel\Errors\ApiException;
use FusionStack\Laravel\Http\RouteAttributes;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Checks the client has the scopes the route needs: those in #[RequiresScope] on the controller
 * and its action, and those passed as middleware parameters (`scope:orders:write,orders:read`).
 * Guests get a 401 `unauthenticated`, clients without a scope a 403 `insufficient_scope`.
 */
final class AuthorizeScopes
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$scopes): Response
    {
        $route = $request->route();
        $required = array_values(array_unique([...$scopes, ...($route instanceof Route ? array_map(fn (RequiresScope $attribute): string => $attribute->scope, RouteAttributes::of($route, RequiresScope::class)) : [])]));

        if ($required === []) {
            return $next($request);
        }

        $client = ApiClient::current($request) ?? throw new AuthenticationException('Authenticate to use this endpoint.');

        foreach ($required as $scope) {
            if (! $client->hasScope($scope)) {
                throw new ApiException(ApiErrorCode::InsufficientScope, "This request needs the [{$scope}] scope.", meta: ['required_scope' => $scope]);
            }
        }

        return $next($request);
    }
}
