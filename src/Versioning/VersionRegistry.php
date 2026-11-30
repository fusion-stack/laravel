<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Versioning;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use Throwable;

/**
 * The API's versions, built from the `api.versions` config.
 *
 * Known versions are `latest`, `default`, every key of `changes` (a version with only additive
 * changes is registered with an empty list) and every entry of `retired`.
 *
 * Changes registered for a version newer than `latest` are unreleased: clients cannot request
 * that version yet, but its changes already apply to every released version, because the
 * application code already speaks the new shape. `api:version:release` makes it the latest.
 *
 * Versions listed in `deprecated`, and released versions older than the newest `keep`, are
 * deprecated. A deprecated version past its sunset counts as retired.
 */
final readonly class VersionRegistry
{
    /**
     * @param  array<string, ApiVersion>  $versions  Keyed by date, oldest first, including unreleased versions.
     * @param  array<string, true>  $retired  Keyed by date.
     * @param  array<string, list<class-string<VersionChange>>>  $changes  Keyed by the date of the version that introduced them, oldest first.
     * @param  array<string, VersionDeprecation>  $deprecations  Keyed by date.
     */
    private function __construct(
        private array $versions,
        public ApiVersion $latest,
        public ApiVersion $default,
        private array $retired,
        private array $changes,
        private array $deprecations,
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
        $changeConfig = is_array($config['changes'] ?? null) ? $config['changes'] : [];
        $changes = array_map($parse, array_keys($changeConfig));
        $retired = array_map($parse, is_array($config['retired'] ?? null) ? $config['retired'] : []);

        foreach ([$default, ...$retired] as $version) {
            if ($version->date > $latest->date) {
                throw new InvalidArgumentException("API version [{$version}] is newer than the latest version [{$latest}].");
            }
        }

        $versions = [];

        foreach ([$latest, $default, ...$changes, ...$retired] as $version) {
            $existing = $versions[$version->date] ?? null;

            if ($existing !== null && $existing->name !== $version->name) {
                throw new InvalidArgumentException("API versions [{$existing}] and [{$version}] share a date. Each date can have only one version.");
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

        $changeClasses = [];

        foreach ($changeConfig as $version => $classes) {
            $changeClasses[ApiVersion::fromString((string) $version)->date] = array_map(
                static fn (mixed $class): string => is_string($class) && is_subclass_of($class, VersionChange::class)
                    ? $class
                    : throw new InvalidArgumentException('API version ['.$version.'] lists ['.(is_string($class) ? $class : get_debug_type($class)).'], which is not a '.VersionChange::class.' class.'),
                array_values(is_array($classes) ? $classes : [$classes]),
            );
        }

        ksort($changeClasses);

        return new self($versions, $latest, $default, $retiredDates, $changeClasses, self::deprecations($config, $versions, $latest, $retiredDates));
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, ApiVersion>  $versions
     * @param  array<string, true>  $retired
     * @return array<string, VersionDeprecation>
     */
    private static function deprecations(array $config, array $versions, ApiVersion $latest, array $retired): array
    {
        // Released, unretired versions, oldest first.
        $released = array_values(array_filter($versions, fn (ApiVersion $version): bool => $version->date <= $latest->date && ! isset($retired[$version->date])));
        $deprecations = [];
        $keep = $config['keep'] ?? null;

        if ($keep !== null) {
            if (! is_int($keep) || $keep < 1) {
                throw new InvalidArgumentException('api.versions.keep must be a whole number of at least 1, or null to keep every version.');
            }

            // Each version is deprecated from the release that pushed it out of the window.
            foreach (array_slice($released, 0, max(0, count($released) - $keep)) as $index => $version) {
                $deprecations[$version->date] = new VersionDeprecation(self::moment($released[$index + $keep]->date, 'keep'));
            }
        }

        foreach (is_array($config['deprecated'] ?? null) ? $config['deprecated'] : [] as $key => $settings) {
            $version = ApiVersion::fromString((string) $key);
            $known = $versions[$version->date] ?? null;

            if ($known === null || ($version->name !== null && $version->name !== $known->name)) {
                throw new InvalidArgumentException("API version [{$key}] is in api.versions.deprecated but is not a version of this API.");
            }

            if ($version->date >= $latest->date) {
                throw new InvalidArgumentException("API version [{$key}] is the latest version or newer, so it cannot be deprecated.");
            }

            $settings = is_array($settings) ? $settings : [];
            $field = "api.versions.deprecated.{$key}";
            $next = array_find($released, fn (ApiVersion $newer): bool => $newer->date > $version->date) ?? $latest;
            $brownouts = [];

            foreach (is_array($settings['brownouts'] ?? null) ? $settings['brownouts'] : [] as $window) {
                $start = self::moment(is_array($window) ? $window['start'] ?? null : null, "{$field}.brownouts");
                $end = self::moment(is_array($window) ? $window['end'] ?? null : null, "{$field}.brownouts");

                if ($end <= $start) {
                    throw new InvalidArgumentException("A brownout in {$field} ends before it starts.");
                }

                $brownouts[] = [$start, $end];
            }

            $deprecations[$version->date] = new VersionDeprecation(
                self::moment($settings['since'] ?? $next->date, "{$field}.since"),
                isset($settings['sunset']) ? self::moment($settings['sunset'], "{$field}.sunset") : null,
                $brownouts,
            );
        }

        return $deprecations;
    }

    /**
     * A date or date and time from config, in UTC unless it names a zone.
     */
    private static function moment(mixed $value, string $field): DateTimeImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }

        try {
            if (! is_string($value)) {
                throw new InvalidArgumentException('Not a string.');
            }

            return new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (Throwable $e) {
            throw new InvalidArgumentException("{$field} needs dates such as \"2027-06-01\" or \"2027-05-04 14:00\".", 0, $e);
        }
    }

    /**
     * The changes introduced by versions newer than the given one, oldest first, optionally only
     * those older than $before.
     *
     * @return list<class-string<VersionChange>>
     */
    public function changesAfter(ApiVersion $version, ?ApiVersion $before = null): array
    {
        $changes = [];

        foreach ($this->changes as $date => $classes) {
            if ($date > $version->date && ($before === null || $date < $before->date)) {
                array_push($changes, ...$classes);
            }
        }

        return $changes;
    }

    /**
     * Every registered change class, keyed by the date of the version that introduced it,
     * oldest first.
     *
     * @return array<string, list<class-string<VersionChange>>>
     */
    public function changes(): array
    {
        return $this->changes;
    }

    /**
     * Find the released version for a requested one. A request for a date matches the version on
     * that date; a request that also names a release must name the same release.
     */
    public function find(ApiVersion $requested): ?ApiVersion
    {
        $version = $this->versions[$requested->date] ?? null;

        if ($version === null
            || $this->isUnreleased($version)
            || ($requested->name !== null && $requested->name !== $version->name)) {
            return null;
        }

        return $version;
    }

    /**
     * Find any known version, released or not, by date.
     */
    public function findByDate(string $date): ?ApiVersion
    {
        return $this->versions[$date] ?? null;
    }

    /**
     * Listed as retired, or deprecated and past its sunset.
     */
    public function isRetired(ApiVersion $version): bool
    {
        return isset($this->retired[$version->date]) || $this->deprecation($version)?->isSunset(Date::now()) === true;
    }

    public function deprecation(ApiVersion $version): ?VersionDeprecation
    {
        return isset($this->retired[$version->date]) ? null : $this->deprecations[$version->date] ?? null;
    }

    /**
     * A short description of the version's state, such as `default, deprecated (sunset 2027-06-01)`.
     */
    public function status(ApiVersion $version): string
    {
        $deprecation = $this->deprecation($version);

        return implode(', ', array_filter([
            $this->isUnreleased($version) ? 'unreleased' : null,
            $version == $this->latest ? 'latest' : null,
            $version == $this->default ? 'default' : null,
            $this->isRetired($version) ? 'retired' : null,
            $deprecation !== null && ! $this->isRetired($version)
                ? 'deprecated'.($deprecation->sunset === null ? '' : ' (sunset '.$deprecation->sunset->format('Y-m-d').')')
                : null,
        ]));
    }

    public function isUnreleased(ApiVersion $version): bool
    {
        return $version->date > $this->latest->date;
    }

    /**
     * Every known version with the changes it introduced, newest first.
     *
     * @return list<array{version: ApiVersion, changes: list<class-string<VersionChange>>}>
     */
    public function history(): array
    {
        $history = [];

        foreach (array_reverse($this->versions) as $date => $version) {
            $history[] = ['version' => $version, 'changes' => $this->changes[$date] ?? []];
        }

        return $history;
    }
}
