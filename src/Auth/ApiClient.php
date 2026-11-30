<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Auth;

use Illuminate\Http\Request;

/**
 * The caller of the API, whatever authenticated it: an API key, a Sanctum token, a Firebase
 * user or anything else a guard returns. A ClientResolver builds it; version pinning, scopes,
 * idempotency and query scoping read it instead of the authenticated model.
 */
final readonly class ApiClient
{
    /** Who idempotency keys belong to. Defaults to the client ID. */
    public string $idempotencyScope;

    /**
     * @param  string  $id  Stable and unique across guards, such as `api_key:42`.
     * @param  list<string>  $scopes  Granted scopes. `*` grants every scope and `orders:*` every `orders:` scope.
     * @param  ?string  $version  The pinned API version, used when a request has no Api-Version header.
     */
    public function __construct(
        public string $id,
        public array $scopes = [],
        public ?string $version = null,
        public ?string $rateLimitTier = null,
        ?string $idempotencyScope = null,
    ) {
        $this->idempotencyScope = $idempotencyScope ?? $id;
    }

    /**
     * The client the request was authenticated as, or null for a guest.
     */
    public static function current(Request $request): ?self
    {
        $client = $request->attributes->get(self::class);

        return $client instanceof self ? $client : null;
    }

    public function hasScope(string $scope): bool
    {
        foreach ($this->scopes as $granted) {
            if ($granted === '*' || $granted === $scope
                || (str_ends_with($granted, ':*') && str_starts_with($scope, substr($granted, 0, -1)))) {
                return true;
            }
        }

        return false;
    }
}
