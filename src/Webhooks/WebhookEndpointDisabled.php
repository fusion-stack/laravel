<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Webhooks;

/**
 * Dispatched when an endpoint is disabled after too many deliveries in a row failed, so the app
 * can tell its owner. WebhookEndpoint::enable() turns it back on.
 */
final readonly class WebhookEndpointDisabled
{
    public function __construct(
        public WebhookEndpoint $endpoint,
        /** The delivery whose failure disabled it. */
        public WebhookDelivery $delivery,
    ) {}
}
