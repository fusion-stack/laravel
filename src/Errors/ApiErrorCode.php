<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Errors;

use Symfony\Component\HttpFoundation\Response;

enum ApiErrorCode: string implements ErrorCode
{
    case BadRequest = 'bad_request';
    case Unauthenticated = 'unauthenticated';
    case Forbidden = 'forbidden';
    case InsufficientScope = 'insufficient_scope';
    case NotFound = 'not_found';
    case MethodNotAllowed = 'method_not_allowed';
    case Conflict = 'conflict';
    case ValidationFailed = 'validation_failed';
    case RateLimited = 'rate_limited';
    case InvalidApiVersion = 'invalid_api_version';
    case ApiVersionRetired = 'api_version_retired';
    case ApiVersionBrownout = 'api_version_brownout';
    case EndpointUnavailableForVersion = 'endpoint_unavailable_for_version';
    case InvalidInclude = 'invalid_include';
    case InvalidFieldset = 'invalid_fieldset';
    case InvalidFilter = 'invalid_filter';
    case InvalidSort = 'invalid_sort';
    case InvalidPage = 'invalid_page';
    case InvalidIdempotencyKey = 'invalid_idempotency_key';
    case IdempotencyKeyMismatch = 'idempotency_key_mismatch';
    case IdempotencyInProgress = 'idempotency_in_progress';
    case HttpError = 'http_error';
    case ServerError = 'server_error';
    case ServiceUnavailable = 'service_unavailable';

    /**
     * The code for an HTTP error status that has no more specific code.
     */
    public static function forStatus(int $status): self
    {
        return match ($status) {
            400 => self::BadRequest,
            401 => self::Unauthenticated,
            403 => self::Forbidden,
            404 => self::NotFound,
            405 => self::MethodNotAllowed,
            409 => self::Conflict,
            422 => self::ValidationFailed,
            429 => self::RateLimited,
            503 => self::ServiceUnavailable,
            default => $status >= 500 ? self::ServerError : self::HttpError,
        };
    }

    public function status(): int
    {
        return match ($this) {
            self::BadRequest, self::InvalidApiVersion, self::HttpError, self::InvalidInclude,
            self::InvalidFieldset, self::InvalidFilter, self::InvalidSort, self::InvalidPage, self::InvalidIdempotencyKey => 400,
            self::Unauthenticated => 401,
            self::Forbidden, self::InsufficientScope => 403,
            self::NotFound => 404,
            self::MethodNotAllowed => 405,
            self::Conflict, self::IdempotencyInProgress => 409,
            self::ApiVersionRetired, self::ApiVersionBrownout, self::EndpointUnavailableForVersion => 410,
            self::ValidationFailed, self::IdempotencyKeyMismatch => 422,
            self::RateLimited => 429,
            self::ServerError => 500,
            self::ServiceUnavailable => 503,
        };
    }

    public function title(): string
    {
        return match ($this) {
            self::InvalidApiVersion => 'Invalid API version',
            self::ApiVersionRetired => 'API version retired',
            self::ApiVersionBrownout => 'API version temporarily unavailable',
            self::EndpointUnavailableForVersion => 'Endpoint unavailable for this API version',
            self::InvalidInclude => 'Invalid include',
            self::InvalidFieldset => 'Invalid sparse fieldset',
            self::InvalidFilter => 'Invalid filter',
            self::InvalidSort => 'Invalid sort',
            self::InvalidPage => 'Invalid page parameter',
            self::InvalidIdempotencyKey => 'Invalid idempotency key',
            self::IdempotencyKeyMismatch => 'Idempotency key reused',
            self::IdempotencyInProgress => 'Request in progress',
            self::InsufficientScope => 'Insufficient scope',
            self::ValidationFailed => 'Validation failed',
            self::RateLimited => 'Too many requests',
            self::HttpError => 'HTTP error',
            default => Response::$statusTexts[$this->status()],
        };
    }
}
