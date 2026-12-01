<?php

namespace FusionStack\Laravel\Auth;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Maps an authenticated identity to an ApiClient. Register one per guard in
 * `api.auth.resolvers`, or replace the fallback `api.auth.resolver`.
 */
interface ClientResolver
{
    public function resolve(Authenticatable $user, string $guard): ApiClient;
}
