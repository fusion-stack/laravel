<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Versioning;

use Illuminate\Http\Request;

final readonly class ResponseContext
{
    public function __construct(
        public Request $request,
        /** The version the client is pinned to. */
        public ApiVersion $version,
        public int $status,
    ) {}
}
