<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Tests\Fixtures\Query;

final class OffsetOrderQuery extends OrderQuery
{
    protected string $pagination = 'offset';

    public function withTotal(bool $total): self
    {
        $this->withTotal = $total;

        return $this;
    }
}
