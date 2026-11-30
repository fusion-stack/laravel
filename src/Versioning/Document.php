<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Versioning;

use Closure;
use stdClass;

/**
 * Walks the resource objects in a JSON:API document: `data` (one object or a list) and every
 * entry in `included`. A document without `data` or `errors` is a plain JSON payload, such as an
 * action endpoint's body, and is treated as one resource whose attributes are its top-level keys.
 *
 * @internal
 */
final class Document
{
    /**
     * Apply a callback to each resource object, optionally only those of the given types.
     *
     * @param  array<array-key, mixed>  $document
     * @param  Closure(array<array-key, mixed>): array<array-key, mixed>  $callback
     * @param  list<string>  $types  Empty for every type.
     * @return array<array-key, mixed>
     */
    public static function mapResources(array $document, Closure $callback, array $types = []): array
    {
        if (! self::isJsonApi($document)) {
            $resource = $callback(['attributes' => $document]);

            return is_array($resource['attributes'] ?? null) ? $resource['attributes'] : [];
        }

        $apply = function (mixed $resource) use ($callback, $types): mixed {
            if (! is_array($resource) || ($types !== [] && ! in_array($resource['type'] ?? null, $types, true))) {
                return $resource;
            }

            return $callback($resource);
        };

        if (is_array($document['data'] ?? null)) {
            $document['data'] = array_is_list($document['data'])
                ? array_map($apply, $document['data'])
                : $apply($document['data']);
        }

        if (is_array($document['included'] ?? null)) {
            $document['included'] = array_map($apply, $document['included']);
        }

        return $document;
    }

    /**
     * The resource types in a JSON:API document's `data` and `included`.
     *
     * @param  array<array-key, mixed>  $document
     * @return list<string>
     */
    public static function types(array $document): array
    {
        $types = [];

        self::mapResources($document, function (array $resource) use (&$types): array {
            if (is_string($resource['type'] ?? null)) {
                $types[$resource['type']] = true;
            }

            return $resource;
        });

        return array_keys($types);
    }

    /**
     * The path to a value in a nested array.
     *
     * @param  array<array-key, mixed>  $array
     * @return list<string>|null
     */
    public static function find(array $array, object $marker): ?array
    {
        foreach ($array as $key => $value) {
            if ($value === $marker) {
                return [(string) $key];
            }

            if (is_array($value) && ($path = self::find($value, $marker)) !== null) {
                return [(string) $key, ...$path];
            }
        }

        return null;
    }

    /**
     * Decode JSON into arrays, keeping empty objects as stdClass so `{}` stays `{}` when the
     * document is encoded again.
     */
    public static function decode(string $json): mixed
    {
        return self::arrays(json_decode($json, false, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<array-key, mixed>  $document
     */
    private static function isJsonApi(array $document): bool
    {
        return array_key_exists('data', $document) || array_key_exists('errors', $document);
    }

    private static function arrays(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);

            return $properties === [] ? $value : array_map(self::arrays(...), $properties);
        }

        return is_array($value) ? array_map(self::arrays(...), $value) : $value;
    }
}
