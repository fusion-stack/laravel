<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Versioning;

use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use stdClass;

/**
 * One breaking change, registered against the version that introduced it in `api.versions.changes`.
 *
 * transformRequest() migrates a payload from the shape before the change to the shape after it;
 * transformResponse() migrates a document back. Both must be pure array operations: no database
 * access and no container lookups. The helpers act on the attributes, relationships and types of
 * the resource objects in `data` and `included` whose type is in $resources, or on all of them
 * when the change matched by route name alone. In a plain JSON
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
     * Frozen actions that serve older versions, by route name (patterns allowed), for endpoints
     * whose change cannot be expressed as a transform. A last resort: the frozen code must be
     * kept working. Older versions get the frozen action instead of the route's own, with the
     * same route parameters after binding; it speaks the shape from before this version, so only
     * older changes still transform its requests and responses. When several versions freeze a
     * route, the oldest one serves the versions before it.
     *
     * Actions are an invokable controller class, `[Controller::class, 'method']` or
     * `'Controller@method'`.
     *
     * @var array<string, string|array{class-string, string}>
     */
    public array $legacyControllers = [];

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
        return $this->mapAttributes($document, errors: false, callback: function (array $attributes) use ($attribute, $value): array {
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
        $document = Document::mapResources($document, function (array $resource) use ($from, $to): array {
            if (is_array($resource['relationships'] ?? null)) {
                $resource['relationships'] = self::renameKey($resource['relationships'], $from, $to);
            }

            return $resource;
        }, $this->typesIn($document));

        return self::mapErrorPointers($document, fn (array $segments): array => array_slice($segments, 0, 3) === ['data', 'relationships', $from]
            ? ['data', 'relationships', $to, ...array_slice($segments, 3)]
            : $segments);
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
        return $this->mapAttributes($document, errors: false, callback: function (array $attributes) use ($attribute, $map): array {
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
     * The types the helpers act on: the listed types present in the document, or every type
     * when the change matched by route name alone.
     *
     * @param  array<array-key, mixed>  $document
     * @return list<string>
     */
    private function typesIn(array $document): array
    {
        return array_values(array_intersect($this->resources, Document::types($document)));
    }

    /**
     * Apply a callback to the attributes of each matching resource object. An empty attributes
     * object stays an object.
     *
     * With $errors, error objects whose pointer names an attribute follow it: the callback runs on
     * a placeholder at the pointer's path, and the pointer moves to wherever the placeholder ends
     * up. So `/data/attributes/full_name` becomes `/data/attributes/name` for a rename, and a plain
     * JSON pointer such as `/quantity` becomes `/qty`.
     *
     * @param  array<array-key, mixed>  $document
     * @param  Closure(array<array-key, mixed>): array<array-key, mixed>  $callback
     * @return array<array-key, mixed>
     */
    private function mapAttributes(array $document, Closure $callback, bool $errors = true): array
    {
        $document = Document::mapResources($document, function (array $resource) use ($callback): array {
            $original = $resource['attributes'] ?? null;
            $attributes = $callback(is_array($original) ? $original : []);

            if ($attributes !== [] || is_array($original)) {
                $resource['attributes'] = $attributes;
            }

            return $resource;
        }, $this->typesIn($document));

        if (! $errors) {
            return $document;
        }

        return self::mapErrorPointers($document, function (array $segments) use ($callback): array {
            if (array_slice($segments, 0, 2) === ['data', 'attributes']) {
                $prefix = ['data', 'attributes'];
            } elseif (($segments[0] ?? null) === 'data') {
                return $segments;
            } else {
                $prefix = [];
            }

            $path = array_slice($segments, count($prefix));

            if ($path === []) {
                return $segments;
            }

            $marker = new stdClass;
            $placeholder = [];
            Arr::set($placeholder, implode('.', $path), $marker);
            $moved = Document::find($callback($placeholder), $marker);

            return $moved === null ? $segments : [...$prefix, ...$moved];
        });
    }

    /**
     * Rewrite the `source.pointer` of each error object in a document.
     *
     * @param  array<array-key, mixed>  $document
     * @param  Closure(list<string>): list<string>  $map  Maps the pointer's decoded segments.
     * @return array<array-key, mixed>
     */
    private static function mapErrorPointers(array $document, Closure $map): array
    {
        if (! is_array($document['errors'] ?? null)) {
            return $document;
        }

        $errors = $document['errors'];

        foreach ($errors as $index => $error) {
            if (! is_array($error) || ! is_array($error['source'] ?? null) || ! is_string($error['source']['pointer'] ?? null)) {
                continue;
            }

            $source = $error['source'];
            $pointer = $source['pointer'];

            if (! str_starts_with($pointer, '/')) {
                continue;
            }

            $segments = array_map(fn (string $segment): string => strtr($segment, ['~1' => '/', '~0' => '~']), explode('/', substr($pointer, 1)));
            $mapped = $map($segments);

            if ($mapped !== $segments) {
                $source['pointer'] = '/'.implode('/', array_map(fn (string $segment): string => strtr($segment, ['~' => '~0', '/' => '~1']), $mapped));
                $error['source'] = $source;
                $errors[$index] = $error;
            }
        }

        $document['errors'] = $errors;

        return $document;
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
