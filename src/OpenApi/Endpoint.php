<?php

declare(strict_types=1);

namespace FusionStack\Laravel\OpenApi;

use Attribute;

/**
 * Describes a controller action in the OpenAPI document.
 *
 *     #[Endpoint('List orders', 'Returns orders for the authenticated account, newest first.')]
 *
 * On a closure route, put it on the closure: Route::get('ping', #[Endpoint('Ping')] fn () => []).
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_CLASS | Attribute::TARGET_FUNCTION)]
final readonly class Endpoint
{
    /**
     * @param  list<string>  $tags  Defaults to the first path segment after the version prefix.
     * @param  ?class-string  $resource  The JsonApiResource the action returns, when its return type does not say, such as for collections without an ApiQuery.
     * @param  ?int  $status  The success status, when it is not 200 (201 for POST requests returning a resource).
     */
    public function __construct(
        public ?string $summary = null,
        public ?string $description = null,
        public array $tags = [],
        public ?string $resource = null,
        public ?int $status = null,
        public bool $hidden = false,
    ) {}
}
