<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Http\Middleware;

use Closure;
use FusionStack\Laravel\Auth\ApiClient;
use FusionStack\Laravel\Auth\RequiresScope;
use FusionStack\Laravel\Errors\ApiErrorCode;
use FusionStack\Laravel\Errors\ApiException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use ReflectionClass;
use ReflectionMethod;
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
        $required = array_values(array_unique([...$scopes, ...($route instanceof Route ? self::attributeScopes($route) : [])]));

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

    /**
     * @return list<string>
     */
    private static function attributeScopes(Route $route): array
    {
        $controller = $route->getControllerClass();

        if ($controller === null || ! class_exists($controller)) {
            return [];
        }

        $method = $route->getActionMethod();
        $attributes = (new ReflectionClass($controller))->getAttributes(RequiresScope::class);

        if (method_exists($controller, $method)) {
            array_push($attributes, ...(new ReflectionMethod($controller, $method))->getAttributes(RequiresScope::class));
        }

        return array_map(fn ($attribute): string => $attribute->newInstance()->scope, $attributes);
    }
}
