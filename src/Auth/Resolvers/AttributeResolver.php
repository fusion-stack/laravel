<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Auth\Resolvers;

use FusionStack\Laravel\Auth\ApiClient;
use FusionStack\Laravel\Auth\ClientResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;

/**
 * Reads the scopes, pinned version and rate limit tier from attributes of the authenticated
 * identity, named in `api.auth.attributes`. Works for Eloquent users and for guards that return
 * token claims, such as Firebase custom claims. The fallback for guards without a resolver.
 */
class AttributeResolver implements ClientResolver
{
    public function __construct(protected readonly Repository $config) {}

    public function resolve(Authenticatable $user, string $guard): ApiClient
    {
        return new ApiClient(
            $user::class.':'.self::identifier($user),
            $this->scopes($user),
            $this->string($user, 'version'),
            $this->string($user, 'rate_limit_tier'),
        );
    }

    /**
     * Scopes as a list, or as a space or comma separated string as in OAuth claims.
     *
     * @return list<string>
     */
    protected function scopes(Authenticatable $user): array
    {
        $scopes = $this->attribute($user, 'scopes');

        if (is_string($scopes)) {
            $scopes = preg_split('/[\s,]+/', $scopes, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        return is_array($scopes) ? array_values(array_filter($scopes, is_string(...))) : [];
    }

    protected function string(Authenticatable $user, string $attribute): ?string
    {
        $value = $this->attribute($user, $attribute);

        return is_string($value) && $value !== '' ? $value : null;
    }

    protected function attribute(Authenticatable $user, string $attribute): mixed
    {
        $name = $this->config->get("api.auth.attributes.{$attribute}");

        return is_string($name) ? data_get($user, $name) : null;
    }

    protected static function identifier(Authenticatable $user): string
    {
        $id = $user->getAuthIdentifier();

        return is_scalar($id) ? (string) $id : (string) json_encode($id);
    }
}
