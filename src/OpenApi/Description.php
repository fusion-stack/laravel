<?php

declare(strict_types=1);

namespace FusionStack\Laravel\OpenApi;

use Attribute;
use BackedEnum;
use ReflectionEnumBackedCase;

/**
 * Explains an error code enum case in the OpenAPI document: when clients get it and what to do.
 * Cases without one are described by their title.
 *
 *     #[Description('The order has shipped or was already cancelled.')]
 *     case OrderNotCancellable = 'order_not_cancellable';
 */
#[Attribute(Attribute::TARGET_CLASS_CONSTANT)]
final readonly class Description
{
    public function __construct(public string $text) {}

    public static function of(BackedEnum $case): ?string
    {
        $attribute = (new ReflectionEnumBackedCase($case::class, $case->name))->getAttributes(self::class)[0] ?? null;

        return $attribute?->newInstance()->text;
    }
}
