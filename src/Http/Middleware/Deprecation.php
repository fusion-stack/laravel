<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Http\Middleware;

use Closure;
use FusionStack\Laravel\Auth\ApiClient;
use FusionStack\Laravel\Versioning\ApiVersion;
use FusionStack\Laravel\Versioning\VersionRegistry;
use FusionStack\Laravel\Versioning\VersionUsage;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Marks responses for deprecated versions with `Deprecation` (RFC 9745), `Sunset` (RFC 8594) and
 * a `Link` to the changelog, errors included, and records which clients use which versions.
 * Does nothing while versioning is off.
 */
final readonly class Deprecation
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
        $version = $request->attributes->get(ApiVersion::class);
        $response = $next($request);

        if (! $version instanceof ApiVersion) {
            return $response;
        }

        $deprecation = $this->container->make(VersionRegistry::class)->deprecation($version);

        if ($deprecation !== null) {
            $response->headers->set('Deprecation', '@'.$deprecation->since->getTimestamp());

            if ($deprecation->sunset !== null) {
                $response->headers->set('Sunset', $deprecation->sunset->setTimezone(new \DateTimeZone('UTC'))->format('D, d M Y H:i:s \G\M\T'));
            }

            $url = $this->config->get('api.versions.changelog_url') ?? $this->config->get('api.versions.upgrade_guide_url');

            if (is_string($url)) {
                $response->headers->set('Link', "<{$url}>; rel=\"deprecation\"; type=\"text/html\"", false);
            }
        }

        $client = ApiClient::current($request);

        if ($client !== null && $this->config->get('api.versions.track_usage')) {
            $this->container->make(VersionUsage::class)->record($client, $version);
        }

        return $response;
    }
}
