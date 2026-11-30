<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Idempotency;

use Illuminate\Http\Request;

/**
 * Dispatched when a stored response is replayed for a retried request.
 */
final readonly class IdempotentReplay
{
    public function __construct(
        public Request $request,
        public string $key,
        public int $status,
    ) {}
}
