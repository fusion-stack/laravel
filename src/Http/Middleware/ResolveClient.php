<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Http\Middleware;

use Closure;
use FusionStack\Laravel\Auth\ApiClient;
use FusionStack\Laravel\Auth\ClientResolver;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tries the guards in `api.auth.guards` in order. The first that authenticates the request
 * becomes the request's guard, and its resolver turns the identity into the request's
 * ApiClient. Guests pass through; routes that need a client require a scope or use `auth`.
 */
final readonly class ResolveClient
{
    public function __construct(
        private Repository $config,
        private Container $container,
        private AuthFactory $auth,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->config->get('api.auth.enabled')) {
            return $next($request);
        }

        /** @var list<string> $guards */
        $guards = $this->config->get('api.auth.guards', []);

        foreach ($guards as $guard) {
            // Skip guards the application does not have, such as sanctum without Laravel Sanctum.
            if ($this->config->get("auth.guards.{$guard}") === null) {
                continue;
            }

            $user = $this->auth->guard($guard)->user();

            if ($user !== null) {
                $this->auth->shouldUse($guard);
                $request->attributes->set(ApiClient::class, $this->resolver($guard)->resolve($user, $guard));

                break;
            }
        }

        return $next($request);
    }

    private function resolver(string $guard): ClientResolver
    {
        $class = $this->config->get("api.auth.resolvers.{$guard}") ?? $this->config->get('api.auth.resolver');
        $resolver = is_string($class) ? $this->container->make($class) : null;

        return $resolver instanceof ClientResolver
            ? $resolver
            : throw new InvalidArgumentException("The resolver for the [{$guard}] guard must implement ".ClientResolver::class.'. Check api.auth.resolvers and api.auth.resolver.');
    }
}
