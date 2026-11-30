<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Versioning;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * When a version was deprecated, when it stops working, and the brownout windows before then.
 */
final readonly class VersionDeprecation
{
    /**
     * @param  list<array{DateTimeImmutable, DateTimeImmutable}>  $brownouts  Start and end of each window.
     */
    public function __construct(
        public DateTimeImmutable $since,
        public ?DateTimeImmutable $sunset = null,
        public array $brownouts = [],
    ) {}

    public function isSunset(DateTimeInterface $at): bool
    {
        return $this->sunset !== null && $at >= $this->sunset;
    }

    /**
     * The end of the brownout window covering the moment, if any.
     */
    public function brownoutEnd(DateTimeInterface $at): ?DateTimeImmutable
    {
        foreach ($this->brownouts as [$start, $end]) {
            if ($at >= $start && $at < $end) {
                return $end;
            }
        }

        return null;
    }
}
