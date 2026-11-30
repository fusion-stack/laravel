<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Console;

use FusionStack\Laravel\Webhooks\WebhookEndpoint;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'api:webhook:create')]
final class CreateWebhookEndpointCommand extends Command
{
    protected $signature = 'api:webhook:create
        {url : Where to send the webhooks}
        {--event=* : An event type to subscribe to, such as order.created or order.*; repeat for several. Defaults to every event}
        {--pin= : The version to pin the endpoint to. Defaults to the latest version}
        {--description= : What the endpoint is for}';

    protected $description = 'Register a webhook endpoint and show its signing secret';

    public function handle(): int
    {
        /** @var list<string> $events */
        $events = $this->option('event');
        $pin = $this->option('pin');
        $description = $this->option('description');

        $endpoint = WebhookEndpoint::register(
            (string) $this->argument('url'),
            $events === [] ? ['*'] : $events,
            is_string($pin) ? $pin : null,
            is_string($description) ? ['description' => $description] : [],
        );

        $this->components->info("Registered webhook endpoint {$endpoint->id}. Use this secret to verify its signatures:");
        $this->line($endpoint->secret);
        $this->components->twoColumnDetail('Events', implode(', ', $endpoint->events));
        $this->components->twoColumnDetail('Pinned to', $endpoint->version ?? 'the default version');

        return self::SUCCESS;
    }
}
