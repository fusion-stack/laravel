<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Testing;

/**
 * The shape of a decoded JSON document, for comparing versions' responses: keys kept, values
 * replaced by their JSON type (`string`, `integer`, `number`, `boolean` or `null`), each list by
 * the shape of its first item. Compare with assertEquals, which ignores object key order.
 *
 * @internal
 */
final class ApiShape
{
    public static function of(mixed $value): mixed
    {
        return match (true) {
            is_array($value) && array_is_list($value) => $value === [] ? [] : [self::of($value[0])],
            is_array($value) => array_map(self::of(...), $value),
            is_string($value) => 'string',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            is_bool($value) => 'boolean',
            default => 'null',
        };
    }
}
