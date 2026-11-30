<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Http\Middleware;

use Closure;
use FusionStack\Laravel\Versioning\ApiVersion;
use FusionStack\Laravel\Versioning\Document;
use FusionStack\Laravel\Versioning\ResponseContext;
use FusionStack\Laravel\Versioning\Transformer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Migrates a JSON response from the latest version down to the pinned version. The response is
 * left untouched when no change applies.
 */
final readonly class TransformResponse
{
    public function __construct(private Container $container) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $version = $request->attributes->get(ApiVersion::class);

        if (! $version instanceof ApiVersion || ! $response instanceof JsonResponse
            || ! ($transformer = $this->container->make(Transformer::class))->hasChangesAfter($version)) {
            return $response;
        }

        $document = Document::decode((string) $response->getContent());

        if (! is_array($document)) {
            return $response;
        }

        $transformed = $transformer->transformResponse($document, new ResponseContext($request, $version, $response->getStatusCode()));

        if ($transformed !== $document) {
            $response->setData($transformed);
        }

        return $response;
    }
}
