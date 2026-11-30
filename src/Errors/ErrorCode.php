<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Errors;

use BackedEnum;

/**
 * A stable, machine-readable error code. Implement it on a string-backed enum to define an
 * application's own codes; the package's codes are in ApiErrorCode.
 */
interface ErrorCode extends BackedEnum
{
    /** The HTTP status used when an ApiException does not set one. */
    public function status(): int;

    /** A short, human-readable summary that does not change between occurrences. */
    public function title(): string;
}
