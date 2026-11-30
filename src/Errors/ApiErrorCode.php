<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Errors;

use FusionStack\Laravel\OpenApi\Description;
use Symfony\Component\HttpFoundation\Response;

enum ApiErrorCode: string implements ErrorCode
{
    #[Description('The request is malformed, such as a body that is not valid JSON.')]
    case BadRequest = 'bad_request';
    #[Description('No credentials were sent, or they are invalid or revoked. Send a valid API key as a bearer token.')]
    case Unauthenticated = 'unauthenticated';
    #[Description('The credentials are valid but do not allow this request.')]
    case Forbidden = 'forbidden';
    #[Description('The API key lacks a scope the endpoint requires. The error\'s meta lists the required scope.')]
    case InsufficientScope = 'insufficient_scope';
    #[Description('The resource or route does not exist, or is not visible to this client.')]
    case NotFound = 'not_found';
    #[Description('The route does not accept this HTTP method.')]
    case MethodNotAllowed = 'method_not_allowed';
    #[Description('The request conflicts with the current state of the resource.')]
    case Conflict = 'conflict';
    #[Description('The request body failed validation. Each error points at the field at fault.')]
    case ValidationFailed = 'validation_failed';
    #[Description('Too many requests. Wait for the seconds in Retry-After before trying again.')]
    case RateLimited = 'rate_limited';
    #[Description('The Api-Version header is not a known, released version.')]
    case InvalidApiVersion = 'invalid_api_version';
    #[Description('The requested API version is retired. Upgrade to a supported version.')]
    case ApiVersionRetired = 'api_version_retired';
    #[Description('The requested API version is deprecated and briefly unavailable, as a warning before its sunset.')]
    case ApiVersionBrownout = 'api_version_brownout';
    #[Description('The endpoint cannot serve the requested API version. Use a newer version for this endpoint.')]
    case EndpointUnavailableForVersion = 'endpoint_unavailable_for_version';
    #[Description('The include parameter names a relationship the endpoint does not allow, or is nested too deeply.')]
    case InvalidInclude = 'invalid_include';
    #[Description('A fields parameter names a type or field the endpoint does not allow.')]
    case InvalidFieldset = 'invalid_fieldset';
    #[Description('A filter names a field or operator the endpoint does not allow.')]
    case InvalidFilter = 'invalid_filter';
    #[Description('The sort parameter names a field the endpoint cannot sort by.')]
    case InvalidSort = 'invalid_sort';
    #[Description('A page parameter is invalid, such as a page size over the maximum or an unknown cursor.')]
    case InvalidPage = 'invalid_page';
    #[Description('The Idempotency-Key header is empty or too long.')]
    case InvalidIdempotencyKey = 'invalid_idempotency_key';
    #[Description('The Idempotency-Key was already used for a different request. Use a new key.')]
    case IdempotencyKeyMismatch = 'idempotency_key_mismatch';
    #[Description('A request with this Idempotency-Key is still running. Retry once it finishes.')]
    case IdempotencyInProgress = 'idempotency_in_progress';
    #[Description('An HTTP error without a more specific code.')]
    case HttpError = 'http_error';
    #[Description('An unexpected server error. Retrying may succeed; quote the request ID when reporting it.')]
    case ServerError = 'server_error';
    #[Description('The API is temporarily unavailable, such as during maintenance. Retry later.')]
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
