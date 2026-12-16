<?php

namespace FusionStack\Laravel\Errors;

use FusionStack\Laravel\Http\Middleware\RequestId;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Renders exceptions as JSON:API error documents for requests matching `api.errors.paths`.
 * Registered with Laravel's exception handler, which has already converted model-not-found and
 * authorisation exceptions into HTTP exceptions.
 */
final readonly class ExceptionRenderer
{
    public const string CONTENT_TYPE = 'application/vnd.api+json';

    public function __construct(
        private Repository $config,
        private Application $app,
    ) {}

    public function render(Throwable $e, Request $request): ?JsonResponse
    {
        /** @var list<string> $paths */
        $paths = $this->config->get('api.errors.paths', ['*']);

        if ($e instanceof HttpResponseException || ! $request->is(...$paths)) {
            return null;
        }

        [$status, $errors, $headers] = match (true) {
            $e instanceof ApiException => [$e->status, [$this->error(
                $e->errorCode, $e->status, $e->getMessage(),
                array_filter(['pointer' => $e->pointer, 'parameter' => $e->parameter, 'header' => $e->header], is_string(...)), $e->links, $e->meta,
            )], $e->headers],
            $e instanceof ValidationException => [$e->status, $this->validationErrors($e, $request), []],
            $e instanceof AuthenticationException => [401, [$this->error(ApiErrorCode::Unauthenticated, 401, $e->getMessage())], []],
            $e instanceof HttpExceptionInterface => [$e->getStatusCode(), [$this->httpError($e)], $e->getHeaders()],
            default => [500, [$this->error(
                ApiErrorCode::ServerError, 500, 'An unexpected error occurred.',
                meta: $this->app->environment('local') ? ['debug' => $this->debug($e)] : [],
            )], []],
        };

        if ($this->config->get('api.request_id.enabled')) {
            $id = RequestId::for($request);
            $errors = array_map(fn (array $error): array => array_merge_recursive($error, ['meta' => ['request_id' => $id]]), $errors);
            $headers[RequestId::HEADER] = $id;
        }

        return new JsonResponse(['errors' => $errors], $status, ['Content-Type' => self::CONTENT_TYPE, ...$headers]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function validationErrors(ValidationException $e, Request $request): array
    {
        $errors = [];

        foreach ($e->validator->errors()->messages() as $field => $messages) {
            $name = $e->validator instanceof Validator ? $e->validator->getDisplayableAttribute($field) : null;

            foreach ($messages as $message) {
                $detail = $name === null ? $message : self::withoutFieldName($message, $name);
                $errors[] = $this->error(ApiErrorCode::ValidationFailed, $e->status, $detail, $this->source($field, $request));
            }
        }

        return $errors;
    }

    /**
     * Replace the field's name in a validation message with "this field", so "The email field is
     * required." becomes "This field is required.". The pointer says which field; the message
     * must not name it, because the name differs between API versions.
     */
    private static function withoutFieldName(string $message, string $name): string
    {
        $name = preg_quote($name, '/');

        // Laravel's messages name the field as "The :attribute", or "The selected :attribute" for
        // rules such as in and exists, so only those forms are replaced: the same word elsewhere,
        // as in "a valid email address", is not the field's name.
        return preg_replace_callback(
            '/\b(the)(?: selected)? '.$name.'(?: field)?(?!\w)/i',
            fn (array $match): string => ($match[1][0] === 'T' ? 'This' : 'this').' field',
            $message,
        ) ?? $message;
    }

    /**
     * Map a validation field to the query parameter or request document member it came from.
     * In a JSON:API document a bare field name refers to an attribute.
     *
     * @return array{parameter: string}|array{pointer: string}
     */
    private function source(string $field, Request $request): array
    {
        $segments = explode('.', $field);

        // A GET or HEAD request has no body, so each field is a query parameter, even one left out.
        if ($request->isMethod('GET') || $request->isMethod('HEAD') || (Arr::has($request->query(), $field) && ! Arr::has($request->post(), $field))) {
            $first = array_shift($segments);

            return ['parameter' => $first.implode('', array_map(fn (string $segment): string => "[{$segment}]", $segments))];
        }

        if ($segments[0] !== 'data' && str_contains((string) $request->headers->get('Content-Type'), self::CONTENT_TYPE)) {
            array_unshift($segments, 'data', 'attributes');
        }

        return ['pointer' => '/'.implode('/', array_map(fn (string $segment): string => strtr($segment, ['~' => '~0', '/' => '~1']), $segments))];
    }

    /**
     * @return array<string, mixed>
     */
    private function httpError(HttpExceptionInterface $e): array
    {
        $status = $e->getStatusCode();
        $code = ApiErrorCode::forStatus($status);

        $detail = match (true) {
            $e->getPrevious() instanceof ModelNotFoundException => 'The requested resource could not be found.',
            $e->getMessage() !== '' => $e->getMessage(),
            default => $this->title($code, $status),
        };

        return $this->error($code, $status, $detail);
    }

    /**
     * @param  array<string, string>  $source
     * @param  array<string, string>  $links
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function error(ErrorCode $code, int $status, string $detail, array $source = [], array $links = [], array $meta = []): array
    {
        return array_filter([
            'status' => (string) $status,
            'code' => $code->value,
            'title' => $this->title($code, $status),
            'detail' => $detail,
            'source' => $source,
            'links' => $links,
            'meta' => $meta,
        ], fn (mixed $value): bool => $value !== []);
    }

    private function title(ErrorCode $code, int $status): string
    {
        return $code === ApiErrorCode::HttpError ? (Response::$statusTexts[$status] ?? $code->title()) : $code->title();
    }

    /**
     * @return array{exception: class-string, message: string, file: string, line: int, trace: list<string>}
     */
    private function debug(Throwable $e): array
    {
        return [
            'exception' => $e::class,
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => array_map(
                fn (array $frame): string => ($frame['file'] ?? '[internal]').':'.($frame['line'] ?? 0).' '.($frame['class'] ?? '').($frame['type'] ?? '').$frame['function'],
                $e->getTrace(),
            ),
        ];
    }
}
