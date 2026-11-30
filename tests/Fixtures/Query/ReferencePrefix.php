<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Tests\Fixtures\Query;

use FusionStack\Laravel\Query\Filter;
use Illuminate\Database\Eloquent\Builder;

final class ReferencePrefix implements Filter
{
    public function operators(): array
    {
        return ['eq'];
    }

    public function apply(Builder $query, string $operator, string $value): void
    {
        $query->where('reference', 'like', $value.'%');
    }
}
