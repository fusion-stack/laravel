<?php

declare(strict_types=1);

namespace FusionStack\Laravel\OpenApi;

use FusionStack\Laravel\Versioning\ApiVersion;
use FusionStack\Laravel\Versioning\VersionChange;
use FusionStack\Laravel\Versioning\VersionRegistry;
use FusionStack\Laravel\Versioning\VersionResolver;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;

/**
 * A Markdown changelog of the API's versions, newest first, built from the version changes. Each
 * change is listed by its $description; a change without one is described from the routes it
 * adds, removes, retires or freezes, or else by its class name.
 */
final readonly class Changelog
{
    public function __construct(
        private VersionRegistry $versions,
        private Router $router,
        private Repository $config,
    ) {}

    public function markdown(bool $unreleased = false): string
    {
        $history = array_values(array_filter(
            $this->versions->history(),
            fn (array $entry): bool => $unreleased || ! $this->versions->isUnreleased($entry['version']),
        ));
        $oldest = array_key_last($history);
        $guide = $this->config->get('api.versions.upgrade_guide_url');
        $lines = [
            '# Changelog',
            '',
            'Breaking changes in each API version, newest first. Requests choose a version with the `'.VersionResolver::HEADER.'` header.'
                .(is_string($guide) ? " See the [upgrade guide]({$guide})." : ''),
        ];

        foreach ($history as $index => ['version' => $version, 'changes' => $changes]) {
            $status = $this->versions->status($version);
            array_push($lines, '', "## {$version}", '');

            if ($status !== '') {
                array_push($lines, '_'.Str::ucfirst($status).'._', '');
            }

            if ($changes === []) {
                $lines[] = $index === $oldest ? 'The first version.' : 'No breaking changes.';

                continue;
            }

            foreach ($changes as $change) {
                $lines[] = '- '.$this->describe(new $change, $version);
            }
        }

        return implode("\n", $lines)."\n";
    }

    private function describe(VersionChange $change, ApiVersion $version): string
    {
        if ($change->description !== '') {
            return $change->description;
        }

        $parts = [
            ...array_map(fn (string $route): string => "Added {$route}", $this->routes($change->addedRoutes)),
            ...array_map(fn (string $route): string => "Removed {$route}", $this->routes($change->removedRoutes)),
            ...array_map(fn (string $route): string => "{$route} is unavailable to versions before {$version}", $this->routes($change->unavailableToOlderVersions)),
            ...array_map(fn (string $route): string => "{$route} changed; versions before {$version} keep the previous behaviour", $this->routes(array_map(strval(...), array_keys($change->legacyControllers)))),
        ];

        return $parts === [] ? Str::headline(class_basename($change)) : implode('; ', $parts);
    }

    /**
     * Each named route matching the patterns as `GET /v1/orders`, or the pattern when none does.
     *
     * @param  list<string>  $patterns
     * @return list<string>
     */
    private function routes(array $patterns): array
    {
        $described = [];

        foreach ($patterns as $pattern) {
            $matched = [];

            foreach ($this->router->getRoutes()->getRoutes() as $route) {
                $name = $route->getName();

                if ($name !== null && Str::is($pattern, $name)) {
                    foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                        $matched[] = $method.' /'.ltrim($route->uri(), '/');
                    }
                }
            }

            array_push($described, ...($matched === [] ? ["`{$pattern}`"] : $matched));
        }

        return $described;
    }
}
