<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Http\Middleware;

use Closure;
use FusionStack\Laravel\Versioning\ApiVersion;
use FusionStack\Laravel\Versioning\VersionRegistry;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds an ETag to successful GET and HEAD responses and answers `If-None-Match` with a
 * `304 Not Modified`. Runs inside TransformResponse, so the ETag hashes the latest-version body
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

        if (! $this->config->get('api.http_cache.etags') || ! $request->isMethodCacheable() || $response->getStatusCode() !== 200) {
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

    private function hash(Request $request, string $content): string
    {
        $version = $request->attributes->get(ApiVersion::class);
        $variant = $version instanceof ApiVersion
            ? $version."\n".implode(',', $this->container->make(VersionRegistry::class)->changesAfter($version))
            : '';

        return hash('xxh128', $variant."\n".$content);
    }
}
