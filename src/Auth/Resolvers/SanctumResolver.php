<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Auth\Resolvers;

use FusionStack\Laravel\Auth\ApiClient;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The resolver for Laravel Sanctum: scopes are the token's abilities, and the pinned version
 * and rate limit tier come from the user's attributes, as for AttributeResolver. A user
 * signed in through Sanctum's cookie (SPA) authentication has every scope, as Sanctum's own
 * tokenCan() does. Sanctum itself is not a dependency.
 */
final class SanctumResolver extends AttributeResolver
{
    public function resolve(Authenticatable $user, string $guard): ApiClient
    {
        $client = parent::resolve($user, $guard);
        $token = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
        // Cookie authentication has no token, or Sanctum's TransientToken, which allows everything.
        $abilities = ! is_object($token) || is_a($token, 'Laravel\\Sanctum\\TransientToken')
            ? ['*']
            : data_get($token, 'abilities');

        return new ApiClient(
            $client->id,
            is_array($abilities) ? array_values(array_filter($abilities, is_string(...))) : [],
            $client->version,
            $client->rateLimitTier,
        );
    }
}
