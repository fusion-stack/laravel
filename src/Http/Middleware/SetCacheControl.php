<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the Cache-Control header for successful GET responses on a route or group, such as
 * `cache-control:public,max-age=60`. HttpCache applies it; #[CacheControl] on a controller wins.
 */
final class SetCacheControl
{
    public const string ATTRIBUTE = 'fusion-stack.cache-control';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$directives): Response
    {
        $request->attributes->set(self::ATTRIBUTE, implode(', ', $directives));

        return $next($request);
    }
}
