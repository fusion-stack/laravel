<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Auth\Resolvers;

use FusionStack\Laravel\Auth\ApiClient;
use FusionStack\Laravel\Auth\ApiKey;
use FusionStack\Laravel\Auth\ClientResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use InvalidArgumentException;

/**
 * The resolver for the built-in `api_key` guard: the key's own scopes, pin and tier.
 */
final class ApiKeyResolver implements ClientResolver
{
    public function resolve(Authenticatable $user, string $guard): ApiClient
    {
        if (! $user instanceof ApiKey) {
            throw new InvalidArgumentException("The [{$guard}] guard returned ".$user::class.', not an '.ApiKey::class.'. Set a resolver for it in api.auth.resolvers.');
        }

        return new ApiClient('api_key:'.$user->id, $user->scopes ?? [], $user->version, $user->rate_limit_tier);
    }
}
