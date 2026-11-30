<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Http\Middleware;

use Closure;
use FusionStack\Laravel\Caching\CachedResponse;
use FusionStack\Laravel\Caching\CacheKey;
use FusionStack\Laravel\Caching\CacheResponse;
use FusionStack\Laravel\Caching\ResponseCacheDriver;
use FusionStack\Laravel\Http\RouteAttributes;
use FusionStack\Laravel\Versioning\LegacyAction;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves the GET responses of actions marked #[CacheResponse] from the cache. Runs inside the
 * version transforms, so it stores the latest version's shape and one entry serves every pinned
 * version, and after authentication, scopes and route middleware such as `can:`, so a hit never
 * skips them. Only 200 responses without cookies are stored. Responses carry
 * `X-Response-Cache: hit` or `miss`.
 */
final readonly class ResponseCache
{
    public const string HEADER = 'X-Response-Cache';

    /** Headers that belong to one delivery of the response. */
    private const array UNSTORED_HEADERS = ['date', 'x-request-id', 'cache-control', self::HEADER];

    public function __construct(
        private Repository $config,
        private Container $container,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $settings = $route instanceof Route ? RouteAttributes::of($route, CacheResponse::class)[0] ?? null : null;

        if ($settings === null || ! $request->isMethodCacheable() || ! $this->config->get('api.response_cache.enabled')) {
            return $next($request);
        }

        $driver = $this->container->make(ResponseCacheDriver::class);
        $key = $this->key($request, $settings);
        $tags = array_map(fn (string $tag): string => self::tag($tag, $route), $settings->tags);

        if (($cached = $driver->get($key, $tags)) !== null) {
            $response = $cached->json
                ? JsonResponse::fromJsonString($cached->body, $cached->status, $cached->headers)
                : new HttpResponse($cached->body, $cached->status, $cached->headers);
            $response->headers->set(self::HEADER, 'hit');

            return $response;
        }

        $response = $next($request);
        $body = $response->getContent();

        if ($response->getStatusCode() === 200 && is_string($body) && $response->headers->getCookies() === []) {
            $headers = array_filter(
                $response->headers->allPreserveCaseWithoutCookies(),
                fn (string $name): bool => ! in_array(strtolower($name), array_map(strtolower(...), self::UNSTORED_HEADERS), true),
                ARRAY_FILTER_USE_KEY,
            );
            /** @var array<string, list<string|null>> $headers */
            $driver->put($key, $tags, new CachedResponse(200, $headers, $body, $response instanceof JsonResponse), $settings->ttl);
            $response->headers->set(self::HEADER, 'miss');
        }

        return $response;
    }

    /**
     * Without the version, so every pinned version shares the latest-version entry, unless a
     * frozen legacy action, which speaks an older shape, serves this request.
     */
    private function key(Request $request, CacheResponse $settings): string
    {
        $key = CacheKey::for($request);
        $key = $request->attributes->get(LegacyAction::class) instanceof LegacyAction ? $key : $key->withoutVersion();

        return (string) ($settings->shared ? $key->account(null) : $key);
    }

    private static function tag(string $tag, Route $route): string
    {
        return (string) preg_replace_callback('/\{(\w+)\}/', function (array $match) use ($route): string {
            $value = $route->parameter($match[1]);
            $value = $value instanceof Model ? $value->getKey() : $value;

            return is_scalar($value) ? (string) $value : $match[0];
        }, $tag);
    }
}
