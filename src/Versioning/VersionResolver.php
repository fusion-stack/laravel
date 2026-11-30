<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Versioning;

use FusionStack\Laravel\Auth\ApiClient;
use FusionStack\Laravel\Errors\ApiErrorCode;
use FusionStack\Laravel\Errors\ApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class VersionResolver
{
    public const string HEADER = 'Api-Version';

    public function __construct(
        private VersionRegistry $registry,
        private ?string $upgradeGuideUrl = null,
    ) {}

    /**
     * Resolve the version a request is pinned to: the `Api-Version` header when present, then the
     * client's pinned version, then the default version.
     *
     * @throws ApiException When the header or pin names an unknown or retired version.
     */
    public function resolve(Request $request): ApiVersion
    {
        $header = trim((string) $request->headers->get(self::HEADER));

        if ($header === '') {
            $header = (string) ApiClient::current($request)?->version;
        }

        if ($header === '') {
            return $this->registry->default;
        }

        $requested = ApiVersion::parse($header);
        $version = $requested === null ? null : $this->registry->find($requested);

        if ($version === null) {
            throw new ApiException(
                ApiErrorCode::InvalidApiVersion,
                "[{$header}] is not a version of this API. The latest version is {$this->registry->latest}.",
                meta: ['latest_version' => (string) $this->registry->latest],
            );
        }

        if ($this->registry->isRetired($version)) {
            throw new ApiException(
                ApiErrorCode::ApiVersionRetired,
                "API version {$version} has been retired. Upgrade to {$this->registry->latest}.",
                meta: ['latest_version' => (string) $this->registry->latest],
                links: $this->upgradeGuideUrl === null ? [] : ['about' => $this->upgradeGuideUrl],
            );
        }

        $now = Date::now();
        $deprecation = $this->registry->deprecation($version);
        $brownoutEnd = $deprecation?->brownoutEnd($now);

        if ($deprecation !== null && $brownoutEnd !== null) {
            $sunset = $deprecation->sunset;

            throw new ApiException(
                ApiErrorCode::ApiVersionBrownout,
                "API version {$version} is deprecated and is switched off until {$brownoutEnd->format('Y-m-d H:i')} UTC as a reminder"
                    .($sunset === null ? '' : " that it stops working on {$sunset->format('Y-m-d')}").". Upgrade to {$this->registry->latest}.",
                meta: array_filter([
                    'latest_version' => (string) $this->registry->latest,
                    'brownout_ends_at' => $brownoutEnd->format(DATE_ATOM),
                    'sunset' => $sunset?->format(DATE_ATOM),
                ]),
                links: $this->upgradeGuideUrl === null ? [] : ['about' => $this->upgradeGuideUrl],
                headers: ['Retry-After' => (string) max(1, $brownoutEnd->getTimestamp() - $now->getTimestamp())],
            );
        }

        return $version;
    }

    /**
     * Check the matched route exists in the version, using the routes that version changes added,
     * removed or made unavailable. Only named routes can be versioned.
     *
     * @throws NotFoundHttpException When the route did not exist yet or was removed.
     * @throws ApiException When the route is unavailable to the version.
     */
    public function assertRouteAvailable(Request $request, ApiVersion $version): void
    {
        $route = $request->route();
        $name = is_object($route) ? $route->getName() : null;
        [$problem, $introduced] = $this->routeProblem($name, $version) ?? [null, null];

        if ($problem === 'missing') {
            throw new NotFoundHttpException("The route {$request->path()} could not be found.");
        }

        if ($problem === 'unavailable' && $introduced !== null) {
            throw new ApiException(
                ApiErrorCode::EndpointUnavailableForVersion,
                "{$request->method()} /{$request->path()} is not available in API version {$version}. Upgrade to {$introduced} or later to use it.",
                meta: ['minimum_version' => (string) $introduced, 'latest_version' => (string) $this->registry->latest],
                links: $this->upgradeGuideUrl === null ? [] : ['about' => $this->upgradeGuideUrl],
            );
        }
    }

    /**
     * Whether a route, by name, can be used in the version.
     */
    public function routeExists(?string $name, ApiVersion $version): bool
    {
        return $this->routeProblem($name, $version) === null;
    }

    /**
     * @return array{'missing'|'unavailable', ApiVersion|null}|null
     */
    private function routeProblem(?string $name, ApiVersion $version): ?array
    {
        if ($name === null) {
            return null;
        }

        foreach ($this->registry->changes() as $date => $classes) {
            $older = $version->date < $date;

            foreach ($classes as $class) {
                $change = new $class;

                if (($older && self::matches($change->addedRoutes, $name)) || (! $older && self::matches($change->removedRoutes, $name))) {
                    return ['missing', null];
                }

                if ($older && self::matches($change->unavailableToOlderVersions, $name)) {
                    return ['unavailable', $this->registry->findByDate($date)];
                }
            }
        }

        return null;
    }

    /**
     * The frozen action that serves the matched route to the version, if a newer version froze
     * it. The oldest such version wins, since its action is the closest to the client's shape.
     */
    public function legacyAction(Request $request, ApiVersion $version): ?LegacyAction
    {
        $route = $request->route();
        $name = is_object($route) ? $route->getName() : null;

        if ($name === null) {
            return null;
        }

        foreach ($this->registry->changes() as $date => $classes) {
            if ($date <= $version->date) {
                continue;
            }

            foreach ($classes as $class) {
                foreach ((new $class)->legacyControllers as $pattern => $action) {
                    if (Str::is($pattern, $name)) {
                        return LegacyAction::from($this->registry->findByDate($date) ?? ApiVersion::fromString($date), $action);
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $patterns
     */
    private static function matches(array $patterns, string $name): bool
    {
        return Str::is($patterns, $name);
    }
}
