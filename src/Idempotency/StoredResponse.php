<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Idempotency;

/**
 * The response to a request made with an idempotency key, kept for replays.
 */
final readonly class StoredResponse
{
    /**
     * @param  string  $fingerprint  Hash of what made the request: body, query and pinned version.
     * @param  array<string, list<string|null>>  $headers
     */
    public function __construct(
        public string $fingerprint,
        public int $status,
        public array $headers,
        public string $body,
    ) {}
}
