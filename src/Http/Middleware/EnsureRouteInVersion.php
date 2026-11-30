<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Http\Middleware;

use Closure;
use FusionStack\Laravel\Versioning\ApiVersion;
use FusionStack\Laravel\Versioning\LegacyAction;
use FusionStack\Laravel\Versioning\VersionResolver;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Returns 404 for routes the pinned version does not have (added later, or removed) and 410
 * `endpoint_unavailable_for_version` for routes made unavailable to it, as declared by version
 * changes, and picks the frozen legacy action for routes a newer version froze. Runs after
 * ResolveVersion so these errors still carry the Api-Version header.
 */
final readonly class EnsureRouteInVersion
{
    public function __construct(private Container $container) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $version = $request->attributes->get(ApiVersion::class);

        if ($version instanceof ApiVersion) {
            $resolver = $this->container->make(VersionResolver::class);
            $resolver->assertRouteAvailable($request, $version);

            if (($legacy = $resolver->legacyAction($request, $version)) !== null) {
                $request->attributes->set(LegacyAction::class, $legacy);
            }
        }

        return $next($request);
    }
}
