<?php

namespace FusionStack\Laravel\Webhooks;

use FusionStack\Laravel\Versioning\ApiVersion;
use FusionStack\Laravel\Versioning\ResponseContext;
use FusionStack\Laravel\Versioning\Transformer;
use FusionStack\Laravel\Versioning\VersionRegistry;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher as Events;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Date;
use Throwable;

/**
 * Sends one delivery: the payload transformed to the endpoint's version, signed with its
 * secret, and the outcome recorded on the delivery. A failed attempt is released back to the
 * queue after the next `api.webhooks.backoff` delay; once they run out the delivery fails.
 */
final class DeliverWebhook implements ShouldQueue
{
    use InteractsWithQueue;

    public ?string $connection = null;

    public ?string $queue = null;

    /** Wait for the transaction that recorded the delivery, so the job can load it. */
    public bool $afterCommit = true;

    public function __construct(public int $deliveryId) {}

    /** One attempt per backoff delay, plus the first. */
    public function tries(): int
    {
        return count(self::delays()) + 1;
    }

    /**
     * Delays for attempts that throw rather than record a failure, such as a payload that fails
     * to build.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return self::delays();
    }

    public function handle(Http $http, Container $container, Repository $config, Events $events): void
    {
        $delivery = WebhookDelivery::query()->with('endpoint')->find($this->deliveryId);

        if ($delivery === null || $delivery->status === WebhookDelivery::DELIVERED) {
            return;
        }

        $endpoint = $delivery->endpoint;

        if (! $endpoint->active) {
            $delivery->update(['status' => WebhookDelivery::FAILED, 'error' => 'The endpoint is disabled.']);

            return;
        }

        $body = json_encode(self::payload($delivery, $endpoint, $container, $config), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $timeout = $config->get('api.webhooks.timeout', 10);
        $started = hrtime(true);
        $status = null;
        $error = null;

        try {
            // A redirect is not followed: it could lead anywhere, and the signed body with it.
            $request = $http->timeout(is_numeric($timeout) ? (int) $timeout : 10)
                ->withoutRedirecting()
                ->withHeaders([
                    'Webhook-Id' => $delivery->event_id,
                    Signer::HEADER => Signer::sign($body, $endpoint->secret, Date::now()->getTimestamp()),
                    'User-Agent' => 'Fusion Stack Webhooks',
                ])
                ->withBody($body, 'application/json');

            if (! $config->get('api.webhooks.allow_private_addresses')) {
                $request->setHandler(new PublicAddressHandler);
            }

            $response = $request->post($endpoint->url);
            $status = $response->status();
            $error = $response->successful() ? null : "The endpoint responded with {$status}.";
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        $attempts = $delivery->attempts + 1;
        $retryIn = $error === null ? null : $this->retryDelay($attempts);

        $delivery->update([
            'status' => match (true) {
                $error === null => WebhookDelivery::DELIVERED,
                $retryIn !== null => WebhookDelivery::PENDING,
                default => WebhookDelivery::FAILED,
            },
            'attempts' => $attempts,
            'response_status' => $status,
            'duration_ms' => intdiv(hrtime(true) - $started, 1_000_000),
            'error' => $error === null ? null : mb_substr($error, 0, 1000),
            'delivered_at' => $error === null ? Date::now() : null,
        ]);

        if ($error === null) {
            if ($endpoint->consecutive_failures > 0) {
                $endpoint->forceFill(['consecutive_failures' => 0])->save();
            }
        } elseif ($retryIn !== null) {
            $this->release($retryIn);
        } else {
            self::countFailure($delivery, $config, $events);
        }
    }

    /** The queue gave up on an attempt that threw. */
    public function failed(?Throwable $e): void
    {
        $delivery = WebhookDelivery::query()->with('endpoint')->find($this->deliveryId);

        if ($delivery === null || $delivery->status !== WebhookDelivery::PENDING) {
            return;
        }

        $delivery->update(['status' => WebhookDelivery::FAILED, 'error' => $e === null ? null : mb_substr($e->getMessage(), 0, 1000)]);
        self::countFailure($delivery, app(Repository::class), app(Events::class));
    }

    /**
     * Seconds until the next attempt, or null when this was the last one. The sync queue runs
     * jobs inline and cannot delay them, so it gets no retries.
     */
    private function retryDelay(int $attempts): ?int
    {
        if ($this->job === null || $this->job instanceof SyncJob) {
            return null;
        }

        return self::delays()[$attempts - 1] ?? null;
    }

    /** @return list<int> */
    private static function delays(): array
    {
        $backoff = config('api.webhooks.backoff');

        return is_array($backoff) ? array_values(array_map(intval(...), array_filter($backoff, is_numeric(...)))) : [];
    }

    /** Disable the endpoint when too many deliveries in a row have failed. */
    private static function countFailure(WebhookDelivery $delivery, Repository $config, Events $events): void
    {
        $endpoint = $delivery->endpoint;
        $endpoint->increment('consecutive_failures');
        $limit = $config->get('api.webhooks.disable_after');

        if (! $endpoint->active || ! is_int($limit) || $limit < 1 || $endpoint->consecutive_failures < $limit) {
            return;
        }

        $endpoint->forceFill(['active' => false, 'disabled_at' => Date::now()])->save();
        $events->dispatch(new WebhookEndpointDisabled($endpoint, $delivery));
    }

    /**
     * The delivery's payload in the endpoint's version: `data` and `included` pass through the
     * version changes newer than it, as a response would. Changes scoped to route names can
     * target an event type as `webhooks.order.created`.
     *
     * @return array<string, mixed>
     */
    public static function payload(WebhookDelivery $delivery, WebhookEndpoint $endpoint, Container $container, Repository $config): array
    {
        $payload = $delivery->payload;

        if (! $config->get('api.versions.enabled') || $config->get('api.versions.latest') === null) {
            return $payload;
        }

        $registry = $container->make(VersionRegistry::class);
        $pinned = $endpoint->version === null ? null : ApiVersion::parse($endpoint->version);
        $version = ($pinned === null ? null : $registry->find($pinned) ?? $registry->findByDate($pinned->date)) ?? $registry->default;

        $request = Request::create('/');
        $route = (new Route(['POST'], '/', []))->name("webhooks.{$delivery->event_type}");
        $request->setRouteResolver(fn (): Route => $route);
        $request->attributes->set(ApiVersion::class, $version);

        $document = array_intersect_key($payload, ['data' => true, 'included' => true]);
        $document = $container->make(Transformer::class)->transformResponse($document, new ResponseContext($request, $version, 200));

        /** @var array<string, mixed> */
        return [
            ...array_diff_key($payload, ['data' => true, 'included' => true]),
            'api_version' => (string) $version,
            ...$document,
        ];
    }
}
