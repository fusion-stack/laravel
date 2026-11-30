<?php

declare(strict_types=1);

namespace FusionStack\Laravel\OpenApi;

use Illuminate\Support\Str;
use Stringable;

/**
 * Turns Laravel validation rules into a JSON Schema for a request body. Rules it does not know,
 * such as `exists` or custom rule objects, add nothing.
 *
 * @internal
 */
final class RuleSchema
{
    /**
     * @param  array<string, mixed>  $rules  Field (dot notation, `*` for list items) => rules.
     * @return array<string, mixed>
     */
    public static function from(array $rules): array
    {
        $root = ['type' => 'object'];

        foreach ($rules as $field => $fieldRules) {
            $root = self::place($root, explode('.', $field), self::rules($fieldRules));
        }

        /** @var array<string, mixed> */
        return self::finish($root);
    }

    /**
     * Encode fields without a known type as `{}` (any value) rather than an empty JSON array.
     *
     * @param  array<array-key, mixed>  $schema
     * @return array<array-key, mixed>
     */
    private static function finish(array $schema): array
    {
        $wrap = fn (mixed $child): mixed => is_array($child) ? ($child === [] ? new \stdClass : self::finish($child)) : $child;

        if (isset($schema['items'])) {
            $schema['items'] = $wrap($schema['items']);
        }

        if (isset($schema['properties']) && is_array($schema['properties'])) {
            $schema['properties'] = array_map($wrap, $schema['properties']);
        }

        return $schema;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $path
     * @param  list<string>  $rules
     * @return array<string, mixed>
     */
    private static function place(array $schema, array $path, array $rules): array
    {
        $segment = array_shift($path);

        if ($segment === null) {
            return self::apply($schema, $rules);
        }

        if ($segment === '*') {
            $schema['type'] = 'array';
            /** @var array<string, mixed> $items */
            $items = $schema['items'] ?? [];
            $schema['items'] = self::place($items, $path, $rules);

            return $schema;
        }

        $schema['type'] = 'object';
        /** @var array<string, array<string, mixed>> $properties */
        $properties = $schema['properties'] ?? [];
        $properties[$segment] = self::place($properties[$segment] ?? [], $path, $rules);
        $schema['properties'] = $properties;

        // A required `a.b` makes `a` required too, as Laravel fails it when `a` is missing; a
        // required `a.*.b` does not, as an empty or missing list has no items to check.
        if (in_array('required', $rules, true) && ! in_array('*', $path, true)) {
            /** @var list<string> $required */
            $required = $schema['required'] ?? [];
            $schema['required'] = array_values(array_unique([...$required, $segment]));
        }

        return $schema;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $rules
     * @return array<string, mixed>
     */
    private static function apply(array $schema, array $rules): array
    {
        $type = null;
        $numeric = false;

        foreach ($rules as $rule) {
            $name = Str::before($rule, ':');
            $arguments = str_contains($rule, ':') ? array_map(fn (?string $value): string => trim((string) $value, '"'), str_getcsv(Str::after($rule, ':'), ',', '"', '')) : [];

            switch (strtolower($name)) {
                case 'string':
                    $type = 'string';
                    break;
                case 'integer':
                case 'int':
                    $type = 'integer';
                    $numeric = true;
                    break;
                case 'numeric':
                case 'decimal':
                    $type = 'number';
                    $numeric = true;
                    break;
                case 'boolean':
                case 'bool':
                case 'accepted':
                    $type = 'boolean';
                    break;
                case 'array':
                    $type = ($schema['type'] ?? null) === 'object' || $arguments !== [] ? 'object' : 'array';
                    break;
                case 'email':
                    $type = 'string';
                    $schema['format'] = 'email';
                    break;
                case 'url':
                    $type = 'string';
                    $schema['format'] = 'uri';
                    break;
                case 'uuid':
                    $type = 'string';
                    $schema['format'] = 'uuid';
                    break;
                case 'ulid':
                    $type = 'string';
                    break;
                case 'date':
                    $type = 'string';
                    $schema['format'] = 'date-time';
                    break;
                case 'in':
                    $schema['enum'] = $arguments;
                    break;
                case 'min':
                case 'max':
                case 'size':
                    $schema['_'.$name] = (float) ($arguments[0] ?? 0);
                    break;
                case 'nullable':
                    $schema['_nullable'] = true;
                    break;
            }
        }

        $type ??= isset($schema['type']) && is_string($schema['type']) ? $schema['type'] : null;

        foreach (['min', 'max', 'size'] as $bound) {
            if (! isset($schema["_{$bound}"])) {
                continue;
            }

            $value = $schema["_{$bound}"];
            unset($schema["_{$bound}"]);
            $value = is_float($value) && floor($value) === $value ? (int) $value : $value;
            $keywords = match (true) {
                $numeric => ['min' => ['minimum'], 'max' => ['maximum'], 'size' => ['minimum', 'maximum']],
                $type === 'array' => ['min' => ['minItems'], 'max' => ['maxItems'], 'size' => ['minItems', 'maxItems']],
                $type === 'string' => ['min' => ['minLength'], 'max' => ['maxLength'], 'size' => ['minLength', 'maxLength']],
                default => [],
            };

            foreach ($keywords[$bound] ?? [] as $keyword) {
                $schema[$keyword] = $value;
            }
        }

        if ($type !== null) {
            $schema['type'] = $type;
        }

        if (isset($schema['_nullable'])) {
            unset($schema['_nullable']);

            if (isset($schema['type'])) {
                $schema['type'] = [$schema['type'], 'null'];
            }

            if (isset($schema['enum']) && is_array($schema['enum'])) {
                $schema['enum'][] = null;
            }
        }

        return $schema;
    }

    /**
     * @return list<string>
     */
    private static function rules(mixed $rules): array
    {
        $rules = is_string($rules) ? explode('|', $rules) : (is_array($rules) ? $rules : [$rules]);

        return array_values(array_filter(array_map(
            fn (mixed $rule): ?string => is_string($rule) ? $rule : ($rule instanceof Stringable ? (string) $rule : null),
            $rules,
        ), fn (?string $rule): bool => $rule !== null && $rule !== ''));
    }
}
