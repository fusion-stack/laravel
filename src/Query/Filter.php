<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Query;

use Illuminate\Database\Eloquent\Builder;

/**
 * A custom filter, for anything a column comparison cannot express, such as a search across
 * several columns or a condition on a relationship. Register it in ApiQuery::$filters by class.
 */
interface Filter
{
    /**
     * The operators clients may use, such as ['eq'] for `filter[name]=value`.
     *
     * @return list<string>
     */
    public function operators(): array;

    /**
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     */
    public function apply(Builder $query, string $operator, string $value): void;
}
