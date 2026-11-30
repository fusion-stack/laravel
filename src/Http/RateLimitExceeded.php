<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Http;

use FusionStack\Laravel\Auth\ApiClient;
use Illuminate\Http\Request;

/**
 * Dispatched when a request is rejected for going over its client's rate limit.
 */
final readonly class RateLimitExceeded
{
    public function __construct(
        public Request $request,
        /** Null for a guest, who is limited by IP address. */
        public ?ApiClient $client,
        public string $tier,
        public int $limit,
    ) {}
}
