<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Versioning;

use InvalidArgumentException;
use Stringable;

/**
 * A date-based API version: `YYYY-MM-DD` with an optional release name, as in `2027-01-15.atlas`.
 * Versions compare by date; the name is a label for the release the version belongs to.
 */
final readonly class ApiVersion implements Stringable
{
    private const string PATTERN = '/\A(\d{4})-(\d{2})-(\d{2})(?:\.([a-z][a-z0-9-]*))?\z/';

    private function __construct(
        public string $date,
        public ?string $name,
    ) {}

    public static function parse(string $value): ?self
    {
        if (preg_match(self::PATTERN, $value, $matches) !== 1
            || ! checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
            return null;
        }

        return new self("{$matches[1]}-{$matches[2]}-{$matches[3]}", ($matches[4] ?? '') === '' ? null : $matches[4]);
    }

    public static function fromString(string $value): self
    {
        return self::parse($value)
            ?? throw new InvalidArgumentException("[{$value}] is not a valid API version. Use YYYY-MM-DD or YYYY-MM-DD.name.");
    }

    public function __toString(): string
    {
        return $this->name === null ? $this->date : "{$this->date}.{$this->name}";
    }
}
