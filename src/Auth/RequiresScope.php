<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Auth;

use Attribute;

/**
 * The scope a controller, or one of its actions, needs. Clients without it get a 403
 * `insufficient_scope`; guests get a 401. Repeat the attribute to require several scopes.
 *
 *     #[RequiresScope('orders:write')]
 *     public function store(...) { ... }
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class RequiresScope
{
    public function __construct(
        public string $scope,
        /** What the scope allows, for the docs. */
        public string $description = '',
    ) {}
}
