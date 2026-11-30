<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Webhooks;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One event sent to one endpoint, with what happened on the last attempt, for debugging.
 *
 * @property int $id
 * @property string $event_id
 * @property string $event_type
 * @property int $webhook_endpoint_id
 * @property array<string, mixed> $payload The event in the latest version's shape.
 * @property string $status pending, delivered or failed.
 * @property int $attempts
 * @property int|null $response_status
 * @property int|null $duration_ms
 * @property string|null $error
 * @property Carbon|null $delivered_at
 * @property-read WebhookEndpoint $endpoint
 */
class WebhookDelivery extends Model
{
    public const string PENDING = 'pending';

    public const string DELIVERED = 'delivered';

    public const string FAILED = 'failed';

    protected $table = 'webhook_deliveries';

    protected $guarded = ['id'];

    /**
     * @return BelongsTo<WebhookEndpoint, $this>
     */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(WebhookEndpoint::class, 'webhook_endpoint_id');
    }

    protected function casts(): array
    {
        return ['payload' => 'array', 'attempts' => 'integer', 'response_status' => 'integer', 'duration_ms' => 'integer', 'delivered_at' => 'datetime'];
    }
}
