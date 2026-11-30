<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Webhooks;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/**
 * Something that happened, sent to the webhook endpoints that subscribe to its type:
 *
 *     final class OrderCreated extends WebhookEvent
 *     {
 *         public string $type = 'order.created';
 *
 *         public function __construct(public Order $order) {}
 *
 *         public function resource(): JsonApiResource
 *         {
 *             return new OrderResource($this->order);
 *         }
 *     }
 *
 *     OrderCreated::dispatch($order);
 *
 * The payload is built once, when the event is dispatched, in the latest version's shape:
 * `{id, type, created_at, data, included}`, with the resource as `data`. Each endpoint gets it
 * transformed to its own version, with `api_version` added.
 */
abstract class WebhookEvent
{
    /** The event type, such as `order.created`. */
    public string $type = '';

    /** @var list<string> Relationships to put in `included`, such as ['customer']. */
    public array $include = [];

    abstract public function resource(): JsonApiResource;

    /**
     * The endpoints' owner, such as the team the order belongs to. Null sends the event to
     * every subscribed endpoint, whoever owns it.
     */
    public function owner(): ?Model
    {
        return null;
    }

    /**
     * Send the event to the subscribed endpoints.
     *
     * @return list<WebhookDelivery>
     */
    public static function dispatch(mixed ...$arguments): array
    {
        /** @phpstan-ignore new.static */
        return app(Dispatcher::class)->dispatch(new static(...$arguments));
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        $request = Request::create('/', 'GET', $this->include === [] ? [] : ['include' => implode(',', $this->include)]);
        $document = $this->resource()->response($request)->getData(true);
        $document = is_array($document) ? $document : [];

        return array_filter([
            'id' => 'evt_'.Str::lower((string) Str::ulid()),
            'type' => $this->type,
            'created_at' => Date::now()->toIso8601String(),
            'data' => $document['data'] ?? null,
            'included' => $document['included'] ?? null,
        ], fn (mixed $value): bool => $value !== null);
    }
}
