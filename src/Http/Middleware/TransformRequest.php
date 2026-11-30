<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Http\Middleware;

use Closure;
use FusionStack\Laravel\Versioning\ApiVersion;
use FusionStack\Laravel\Versioning\RequestContext;
use FusionStack\Laravel\Versioning\Transformer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Migrates a JSON request body from the pinned version up to the latest version, so controllers
 * only see the latest shape. Does nothing when no version was resolved.
 */
final readonly class TransformRequest
{
    public function __construct(private Container $container) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $version = $request->attributes->get(ApiVersion::class);

        if ($version instanceof ApiVersion && $request->isJson()
            && ($transformer = $this->container->make(Transformer::class))->hasChangesAfter($version)) {
            $payload = $request->json()->all();
            $transformed = $transformer->transformRequest($payload, new RequestContext($request, $version));

            if ($transformed !== $payload) {
                // For JSON requests this is also the bag behind input() and validation.
                $request->json()->replace($transformed);
            }
        }

        return $next($request);
    }
}
