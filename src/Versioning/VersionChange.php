<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Versioning;

use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * One breaking change, registered against the version that introduced it in `api.versions.changes`.
 *
 * transformRequest() migrates a payload from the shape before the change to the shape after it;
 * transformResponse() migrates a document back. Both must be pure array operations: no database
 * access and no container lookups. The helpers act on the attributes, relationships and types of
 * the resource objects in `data` and `included` whose type is in $resources. In a plain JSON
 * payload, attributes are the top-level keys.
 */
abstract class VersionChange
{
    /** What changed, written for API consumers. Feeds the changelog. */
    public string $description = '';

    /**
     * The resource types or route names (patterns such as `baskets.*` allowed) this change
     * touches. The change is skipped for requests and responses that match none of them.
     * Empty means every request and response.
     *
     * @var list<string>
     */
    public array $resources = [];

    /**
     * Route names (patterns allowed) this version added. Older versions get a 404, as if the
     * route did not exist.
     *
     * @var list<string>
     */
    public array $addedRoutes = [];

    /**
     * Route names (patterns allowed) this version removed. The routes stay in the application for
     * older clients; this version and newer get a 404.
     *
     * @var list<string>
     */
    public array $removedRoutes = [];

    /**
     * Route names (patterns allowed) that older versions can no longer use, because their
     * responses cannot be translated to the old shape. Older versions get a 410
     * `endpoint_unavailable_for_version`; the rest of the API keeps working for them.
     *
     * @var list<string>
     */
    public array $unavailableToOlderVersions = [];

    /**
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    public function transformRequest(array $payload, RequestContext $context): array
    {
        return $payload;
    }

    /**
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed>
     */
    public function transformResponse(array $document, ResponseContext $context): array
    {
        return $document;
    }

    /**
     * @param  list<string>  $types  The resource types in the payload or document.
     */
    final public function appliesTo(array $types, ?string $routeName): bool
    {
        if ($this->resources === []) {
            return true;
        }

        foreach ($this->resources as $resource) {
            if (in_array($resource, $types, true) || ($routeName !== null && Str::is($resource, $routeName))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed>
     */
    protected function renameAttribute(array $document, string $from, string $to): array
    {
        return $this->mapAttributes($document, fn (array $attributes): array => self::renameKey($attributes, $from, $to));
    }

    /**
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed>
     */
    protected function removeAttribute(array $document, string $attribute): array
    {
        return $this->mapAttributes($document, fn (array $attributes): array => self::forget($attributes, $attribute));
    }

    /**
     * Add an attribute when it is missing, such as one a newer version removed. The value can be a
     * closure that computes it from the resource's attributes.
     *
     * @param  array<array-key, mixed>  $document
     * @param  mixed|Closure(array<array-key, mixed>): mixed  $value
     * @return array<array-key, mixed>
     */
    protected function addAttribute(array $document, string $attribute, mixed $value = null): array
    {
        return $this->mapAttributes($document, function (array $attributes) use ($attribute, $value): array {
            if (! Arr::has($attributes, $attribute)) {
                Arr::set($attributes, $attribute, $value instanceof Closure ? $value($attributes) : $value);
            }

            return $attributes;
        });
    }

    /**
     * Move an attribute to another path, using dot notation for nested attributes.
     *
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed>
     */
    protected function moveAttribute(array $document, string $from, string $to): array
    {
        return $this->mapAttributes($document, function (array $attributes) use ($from, $to): array {
            if (! Arr::has($attributes, $from)) {
                return $attributes;
            }

            $value = Arr::get($attributes, $from);
            $attributes = self::forget($attributes, $from);
            Arr::set($attributes, $to, $value);

            return $attributes;
        });
    }

    /**
     * Rename a resource type, in resource objects and in relationship linkage, whatever $resources
     * lists.
     *
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed>
     */
    protected function renameType(array $document, string $from, string $to): array
    {
        $rename = fn (mixed $identifier): mixed => is_array($identifier) && ($identifier['type'] ?? null) === $from
            ? [...$identifier, 'type' => $to]
            : $identifier;

        return Document::mapResources($document, function (array $resource) use ($from, $to, $rename): array {
            if (($resource['type'] ?? null) === $from) {
                $resource['type'] = $to;
            }

            if (is_array($resource['relationships'] ?? null)) {
                $resource['relationships'] = array_map(function (mixed $relationship) use ($rename): mixed {
                    if (! is_array($relationship) || ! is_array($relationship['data'] ?? null)) {
                        return $relationship;
                    }

                    $relationship['data'] = array_is_list($relationship['data'])
                        ? array_map($rename, $relationship['data'])
                        : $rename($relationship['data']);

                    return $relationship;
                }, $resource['relationships']);
            }

            return $resource;
        });
    }

    /**
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed>
     */
    protected function renameRelationship(array $document, string $from, string $to): array
    {
        return Document::mapResources($document, function (array $resource) use ($from, $to): array {
            if (is_array($resource['relationships'] ?? null)) {
                $resource['relationships'] = self::renameKey($resource['relationships'], $from, $to);
            }

            return $resource;
        }, $this->resources);
    }

    /**
     * Replace an attribute's values. Values missing from the map are kept.
     *
     * @param  array<array-key, mixed>  $document
     * @param  array<array-key, mixed>  $map  From value => to value.
     * @return array<array-key, mixed>
     */
    protected function mapEnumValues(array $document, string $attribute, array $map): array
    {
        return $this->mapAttributes($document, function (array $attributes) use ($attribute, $map): array {
            $value = Arr::get($attributes, $attribute);

            if ((is_string($value) || is_int($value)) && array_key_exists($value, $map)) {
                Arr::set($attributes, $attribute, $map[$value]);
            }

            return $attributes;
        });
    }

    /**
     * Move top-level attributes into an object attribute.
     *
     * @param  array<array-key, string>  $attributes  Attribute names, or attribute => nested name.
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed>
     */
    protected function nestAttributes(array $document, array $attributes, string $into): array
    {
        return $this->mapAttributes($document, function (array $values) use ($attributes, $into): array {
            $nested = is_array($values[$into] ?? null) ? $values[$into] : [];
            $found = false;

            foreach ($attributes as $from => $to) {
                $from = is_int($from) ? $to : $from;

                if (array_key_exists($from, $values)) {
                    $nested[$to] = $values[$from];
                    unset($values[$from]);
                    $found = true;
                }
            }

            if ($found) {
                $values[$into] = $nested;
            }

            return $values;
        });
    }

    /**
     * Move an object attribute's members to top-level attributes, removing the object.
     *
     * @param  array<array-key, string>  $attributes  Members to move, or member => attribute name. Empty for every member.
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed>
     */
    protected function flattenAttributes(array $document, string $from, array $attributes = []): array
    {
        return $this->mapAttributes($document, function (array $values) use ($from, $attributes): array {
            if (! is_array($values[$from] ?? null)) {
                return $values;
            }

            $nested = $values[$from];
            unset($values[$from]);

            if ($attributes === []) {
                $attributes = array_map(strval(...), array_keys($nested));
            }

            foreach ($attributes as $member => $to) {
                $member = is_int($member) ? $to : $member;

                if (array_key_exists($member, $nested)) {
                    $values[$to] = $nested[$member];
                }
            }

            return $values;
        });
    }

    /**
     * Apply a callback to the attributes of each matching resource object. An empty attributes
     * object stays an object.
     *
     * @param  array<array-key, mixed>  $document
     * @param  Closure(array<array-key, mixed>): array<array-key, mixed>  $callback
     * @return array<array-key, mixed>
     */
    private function mapAttributes(array $document, Closure $callback): array
    {
        return Document::mapResources($document, function (array $resource) use ($callback): array {
            $original = $resource['attributes'] ?? null;
            $attributes = $callback(is_array($original) ? $original : []);

            if ($attributes !== [] || is_array($original)) {
                $resource['attributes'] = $attributes;
            }

            return $resource;
        }, $this->resources);
    }

    /**
     * Remove a dot-notation path, and any parent objects it leaves empty.
     *
     * @param  array<array-key, mixed>  $attributes
     * @return array<array-key, mixed>
     */
    private static function forget(array $attributes, string $path): array
    {
        Arr::forget($attributes, $path);

        while (str_contains($path, '.')) {
            $path = Str::beforeLast($path, '.');

            if (Arr::get($attributes, $path) !== []) {
                break;
            }

            Arr::forget($attributes, $path);
        }

        return $attributes;
    }

    /**
     * Rename an array key in place, keeping the order of the keys.
     *
     * @param  array<array-key, mixed>  $array
     * @return array<array-key, mixed>
     */
    private static function renameKey(array $array, string $from, string $to): array
    {
        if (! array_key_exists($from, $array)) {
            return $array;
        }

        $renamed = [];

        foreach ($array as $key => $value) {
            if ($key === $from) {
                $renamed[$to] = $value;
            } elseif ($key !== $to) {
                $renamed[$key] = $value;
            }
        }

        return $renamed;
    }
}
