<?php

namespace FusionStack\Laravel\OpenApi;

use Attribute;
use FusionStack\Laravel\Query\ApiQuery;
use ReflectionClass;

/**
 * Describes a field of a JsonApiResource or a FormRequest in the OpenAPI document. Repeat it on
 * the class, one per field, or return the same from a describe() method, whose entries win:
 *
 *     #[Describe('status', 'Where the order is in fulfilment.', values: ['paid' => 'Paid, not yet shipped'])]
 *     final class OrderResource extends JsonApiResource { ... }
 *
 *     public function describe(): array
 *     {
 *         return [
 *             'currency' => ['description' => 'ISO 4217 code.', 'example' => 'GBP'],
 *             'reference' => 'Shown to customers on receipts.',
 *         ];
 *     }
 *
 * Name fields in the latest version; older versions' docs show them under their old names. On a
 * resource, a field is an attribute or relationship. On a form request, it is a rule key, or for
 * JSON:API bodies the attribute or relationship name alone (`total_cents` for
 * `data.attributes.total_cents`). On an ApiQuery, the attribute describes a filter.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class Describe
{
    /**
     * @param  mixed  $example  An example value; null for none. Request examples use it.
     * @param  array<array-key, string>  $values  What each allowed value means, such as ['paid' => 'Paid, not yet shipped']. Also limits the field to these values.
     * @param  bool  $nullable  Whether a resource attribute that is not a nullable column can also be null. Form requests and relationships ignore it.
     */
    public function __construct(
        public string $field,
        public ?string $description = null,
        public mixed $example = null,
        public array $values = [],
        public bool $nullable = false,
    ) {}

    /**
     * The fields a resource or form request describes, by field.
     *
     * @return array<string, self>
     */
    public static function fieldsOf(object $describable): array
    {
        $fields = [];

        foreach ((new ReflectionClass($describable))->getAttributes(self::class) as $attribute) {
            $describe = $attribute->newInstance();
            $fields[$describe->field] = $describe;
        }

        // ApiQuery::describe() returns what clients may ask for, not descriptions.
        $described = method_exists($describable, 'describe') && ! $describable instanceof ApiQuery ? $describable->describe() : [];

        foreach (is_array($described) ? $described : [] as $field => $value) {
            $field = (string) $field;
            $describe = match (true) {
                $value instanceof self => $value,
                is_string($value) => new self($field, $value),
                is_array($value) => new self(
                    $field,
                    is_string($value['description'] ?? null) ? $value['description'] : null,
                    $value['example'] ?? null,
                    is_array($value['values'] ?? null) ? array_filter($value['values'], is_string(...)) : [],
                    ($value['nullable'] ?? false) === true,
                ),
                default => null,
            };

            if ($describe !== null) {
                $fields[$field] = $describe;
            }
        }

        return $fields;
    }

    /**
     * The field's schema with this description, example and allowed values.
     *
     * @param  array<array-key, mixed>  $schema
     * @return array<array-key, mixed>
     */
    public function apply(array $schema): array
    {
        if ($this->description !== null) {
            $schema['description'] = $this->description;
        }

        if ($this->example !== null) {
            $schema['examples'] = [$this->example];
            // Fields that are not columns, such as accessors, are typed by their example.
            $schema += self::exampleType($this->example) ?? [];
        }

        if ($this->values !== []) {
            $integers = ($schema['type'] ?? null) === 'integer' || (is_array($schema['type'] ?? null) && in_array('integer', $schema['type'], true));
            $schema['enum'] ??= array_map(fn (int|string $value): int|string => $integers ? (int) $value : (string) $value, array_keys($this->values));
            $schema['x-enumDescriptions'] = array_combine(array_map(strval(...), array_keys($this->values)), $this->values);
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function exampleType(mixed $example): ?array
    {
        return match (true) {
            is_string($example) => ['type' => 'string'],
            is_int($example) => ['type' => 'integer'],
            is_float($example) => ['type' => 'number'],
            is_bool($example) => ['type' => 'boolean'],
            is_array($example) && array_is_list($example) => ['type' => 'array'] + ($example === [] ? [] : ['items' => self::exampleType($example[0]) ?? new \stdClass]),
            is_array($example) => ['type' => 'object'],
            default => null,
        };
    }
}
