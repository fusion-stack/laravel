<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Caching;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;

/**
 * Flushes response cache tags when the model is saved or deleted: by default its table, such
 * as `orders`, and the record, such as `orders:42`. Override responseCacheTags() to flush more,
 * such as a parent's tag.
 *
 * @mixin Model
 */
trait FlushesResponseCache
{
    public static function bootFlushesResponseCache(): void
    {
        $flush = static function (Model $model): void {
            /** @var list<string> $tags */
            $tags = method_exists($model, 'responseCacheTags') ? $model->responseCacheTags() : [];
            Container::getInstance()->make(ResponseCacheDriver::class)->flush($tags);
        };

        static::saved($flush);
        static::deleted($flush);
    }

    /**
     * @return list<string>
     */
    public function responseCacheTags(): array
    {
        $key = $this->getKey();

        return [$this->getTable(), $this->getTable().':'.(is_scalar($key) ? (string) $key : '')];
    }
}
