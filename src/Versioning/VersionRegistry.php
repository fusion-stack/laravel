<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Versioning;

use InvalidArgumentException;

/**
 * The API's versions, built from the `api.versions` config.
 *
 * Known versions are `latest`, `default`, every key of `changes` (a version with only additive
 * changes is registered with an empty list) and every entry of `retired`.
 */
final readonly class VersionRegistry
{
    /**
     * @param  array<string, ApiVersion>  $versions  Keyed by date, oldest first.
     * @param  array<string, true>  $retired  Keyed by date.
     */
    private function __construct(
        private array $versions,
        public ApiVersion $latest,
        public ApiVersion $default,
        private array $retired,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): self
    {
        if (($config['latest'] ?? null) === null) {
            throw new InvalidArgumentException('Set api.versions.latest when versioning is enabled.');
        }

        $parse = static fn (mixed $value): ApiVersion => is_string($value)
            ? ApiVersion::fromString($value)
            : throw new InvalidArgumentException('API versions must be strings, such as "2026-11-30".');

        $latest = $parse($config['latest']);
        $default = ($config['default'] ?? null) === null ? $latest : $parse($config['default']);
        $changes = array_map($parse, array_keys(is_array($config['changes'] ?? null) ? $config['changes'] : []));
        $retired = array_map($parse, is_array($config['retired'] ?? null) ? $config['retired'] : []);

        $versions = [];

        foreach ([$latest, $default, ...$changes, ...$retired] as $version) {
            $existing = $versions[$version->date] ?? null;

            if ($existing !== null && $existing->name !== $version->name) {
                throw new InvalidArgumentException("API versions [{$existing}] and [{$version}] share a date. Each date can have only one version.");
            }

            if ($version->date > $latest->date) {
                throw new InvalidArgumentException("API version [{$version}] is newer than the latest version [{$latest}].");
            }

            $versions[$version->date] = $version;
        }

        ksort($versions);

        $retiredDates = array_fill_keys(array_map(fn (ApiVersion $version): string => $version->date, $retired), true);

        foreach ([$latest, $default] as $version) {
            if (isset($retiredDates[$version->date])) {
                throw new InvalidArgumentException("API version [{$version}] is the latest or default version, so it cannot be retired.");
            }
        }

        return new self($versions, $latest, $default, $retiredDates);
    }

    /**
     * Find the registered version for a requested one. A request for a date matches the version on
     * that date; a request that also names a release must name the same release.
     */
    public function find(ApiVersion $requested): ?ApiVersion
    {
        $version = $this->versions[$requested->date] ?? null;

        if ($version === null || ($requested->name !== null && $requested->name !== $version->name)) {
            return null;
        }

        return $version;
    }

    public function isRetired(ApiVersion $version): bool
    {
        return isset($this->retired[$version->date]);
    }
}
