<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Assigns every request an ID: a valid incoming `X-Request-Id`, otherwise a generated `req_…` ID.
 * The ID is echoed in the response header and added to the log context.
 */
final readonly class RequestId
{
    public const string HEADER = 'X-Request-Id';

    private const string PATTERN = '/\A[A-Za-z0-9._:-]{1,128}\z/';

    public function __construct(private Repository $config) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->config->get('api.request_id.enabled')) {
            return $next($request);
        }

        $id = self::for($request);
        Context::add('request_id', $id);

        $response = $next($request);
        $response->headers->set(self::HEADER, $id);

        return $response;
    }

    /**
     * The request's ID, assigned on first use so error responses carry it even when the
     * exception happened before this middleware ran.
     */
    public static function for(Request $request): string
    {
        $id = $request->attributes->get(self::class);

        if (is_string($id)) {
            return $id;
        }

        $incoming = $request->headers->get(self::HEADER);
        $id = is_string($incoming) && preg_match(self::PATTERN, $incoming) === 1
            ? $incoming
            : 'req_'.Str::lower((string) Str::ulid());

        $request->attributes->set(self::class, $id);

        return $id;
    }
}
