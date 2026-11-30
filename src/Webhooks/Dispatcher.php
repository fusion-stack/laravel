<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Webhooks;

use Illuminate\Contracts\Bus\Dispatcher as Bus;
use Illuminate\Contracts\Config\Repository;

/**
 * Records a delivery of an event for each active endpoint that subscribes to it, and queues
 * them. The payload is built once, in the latest version's shape.
 */
final readonly class Dispatcher
{
    public function __construct(
        private Bus $bus,
        private Repository $config,
    ) {}

    /**
     * @return list<WebhookDelivery>
     */
    public function dispatch(WebhookEvent $event): array
    {
        $owner = $event->owner();
        $query = WebhookEndpoint::query()->where('active', true);

        if ($owner !== null) {
            $query->where('owner_type', $owner->getMorphClass())->where('owner_id', $owner->getKey());
        }

        $endpoints = $query->get()->filter(fn (WebhookEndpoint $endpoint): bool => $endpoint->subscribesTo($event->type));

        if ($endpoints->isEmpty()) {
            return [];
        }

        $payload = $event->payload();
        $deliveries = [];

        foreach ($endpoints as $endpoint) {
            $delivery = $endpoint->deliveries()->create([
                'event_id' => $payload['id'],
                'event_type' => $event->type,
                'payload' => $payload,
                'status' => WebhookDelivery::PENDING,
            ]);

            $job = new DeliverWebhook($delivery->id);
            $connection = $this->config->get('api.webhooks.connection');
            $queue = $this->config->get('api.webhooks.queue');
            $job->connection = is_string($connection) ? $connection : null;
            $job->queue = is_string($queue) ? $queue : null;
            $this->bus->dispatch($job);
            $deliveries[] = $delivery;
        }

        return $deliveries;
    }
}
