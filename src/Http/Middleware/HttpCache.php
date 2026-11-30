<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Http\Middleware;

use Closure;
use FusionStack\Laravel\Caching\CacheControl;
use FusionStack\Laravel\Http\RouteAttributes;
use FusionStack\Laravel\Versioning\ApiVersion;
use FusionStack\Laravel\Versioning\VersionRegistry;
use FusionStack\Laravel\Versioning\VersionResolver;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets Vary on GET and HEAD responses, and Cache-Control and an ETag on successful ones, and
 * answers `If-None-Match` with a `304 Not Modified`. Cache-Control comes from #[CacheControl]
 * on the action or controller, then `cache-control:` route middleware, then config. Runs inside TransformResponse, so the ETag hashes the latest-version body
 * the controller produced, combined with the pinned version and the changes that apply to it:
 * each version gets its own ETag, a new version change gives old clients new ETags, and a 304
 * skips the down-transform. The ETag is weak, because servers and proxies may re-encode the body.
 */
final readonly class HttpCache
{
    public function __construct(
        private Repository $config,
        private Container $container,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethodCacheable()) {
            return $response;
        }

        // One header line: some proxies read only the first Vary line.
        /** @var list<string> $existing */
        $existing = $response->getVary();
        $response->headers->set('Vary', implode(', ', array_unique([...$existing, ...$this->vary()])));

        if ($response->getStatusCode() !== 200) {
            return $response;
        }

        $cacheControl = $this->cacheControl($request);

        if ($cacheControl !== null) {
            $response->headers->set('Cache-Control', $cacheControl);
        }

        if (! $this->config->get('api.http_cache.etags')) {
            return $response;
        }

        $content = $response->getContent();

        // An ETag the application set itself is kept.
        if ($response->getEtag() === null) {
            if (! is_string($content) || $content === '') {
                return $response;
            }

            $response->setEtag($this->hash($request, $content), weak: true);
        }

        if (! $response->isNotModified($request)) {
            return $response;
        }

        // A fresh response, so the transforms and other steps see no body to work on.
        return new HttpResponse('', 304, $response->headers->all());
    }

    /**
     * @return list<string>
     */
    private function vary(): array
    {
        /** @var list<string> $headers */
        $headers = $this->config->get('api.http_cache.vary', []);

        return $this->config->get('api.versions.enabled')
            ? $headers
            : array_values(array_filter($headers, fn (string $header): bool => strcasecmp($header, VersionResolver::HEADER) !== 0));
    }

    private function cacheControl(Request $request): ?string
    {
        $route = $request->route();
        $attribute = $route instanceof Route ? RouteAttributes::of($route, CacheControl::class)[0] ?? null : null;

        if ($attribute !== null) {
            return $attribute->header();
        }

        $value = $request->attributes->get(SetCacheControl::ATTRIBUTE) ?? $this->config->get('api.http_cache.cache_control');

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function hash(Request $request, string $content): string
    {
        $version = $request->attributes->get(ApiVersion::class);
        $variant = $version instanceof ApiVersion
            ? $version."\n".implode(',', $this->container->make(VersionRegistry::class)->changesAfter($version))
            : '';

        return hash('xxh128', $variant."\n".$content);
    }
}
