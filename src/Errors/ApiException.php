<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Errors;

use RuntimeException;
use Throwable;

/**
 * A business rule failure, rendered as a JSON:API error object with a stable code:
 *
 *     throw new ApiException(AppErrorCode::InvoiceNotFinalised, 'Finalise the invoice before sending it.');
 */
class ApiException extends RuntimeException
{
    public readonly int $status;

    /**
     * @param  ?string  $detail  Explanation specific to this occurrence; defaults to the code's title.
     * @param  ?int  $status  Defaults to the code's status.
     * @param  ?string  $pointer  JSON pointer to the request document member that caused the error.
     * @param  ?string  $parameter  The query parameter that caused the error, such as `filter[status]`.
     * @param  ?string  $header  The request header that caused the error, such as `Idempotency-Key`.
     * @param  array<string, mixed>  $meta
     * @param  array<string, string>  $links  Error object links, such as `about`.
     * @param  array<string, string>  $headers  Response headers.
     */
    public function __construct(
        public readonly ErrorCode $errorCode,
        ?string $detail = null,
        ?int $status = null,
        public readonly ?string $pointer = null,
        public readonly ?string $parameter = null,
        public readonly ?string $header = null,
        public readonly array $meta = [],
        public readonly array $links = [],
        public readonly array $headers = [],
        ?Throwable $previous = null,
    ) {
        $this->status = $status ?? $errorCode->status();

        parent::__construct($detail ?? $errorCode->title(), 0, $previous);
    }
}
