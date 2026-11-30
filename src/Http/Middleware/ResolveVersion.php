<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Http\Middleware;

use Closure;
use FusionStack\Laravel\Versioning\ApiVersion;
use FusionStack\Laravel\Versioning\VersionResolver;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the version the request is pinned to, stores it as the request attribute
 * `ApiVersion::class`, and echoes it in the `Api-Version` response header.
 * Does nothing while versioning is off.
 */
final readonly class ResolveVersion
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
        if (! $this->config->get('api.versions.enabled')) {
            return $next($request);
        }

        $version = $this->container->make(VersionResolver::class)->resolve($request);
        $request->attributes->set(ApiVersion::class, $version);

        $response = $next($request);
        $response->headers->set(VersionResolver::HEADER, (string) $version);

        return $response;
    }
}
