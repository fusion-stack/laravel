<?php

use FusionStack\Laravel\Tests\Fixtures\Query\Customer;
use FusionStack\Laravel\Tests\Fixtures\Query\Order;
use FusionStack\Laravel\Tests\Fixtures\Query\OrderResource;
use FusionStack\Laravel\Tests\Fixtures\Query\RenameClientsToCustomers;
use FusionStack\Laravel\Tests\Fixtures\Query\RenameOrderAmountToTotal;
use FusionStack\Laravel\Versioning\ResponseContext;
use FusionStack\Laravel\Versioning\VersionChange;
use FusionStack\Laravel\Webhooks\DeliverWebhook;
use FusionStack\Laravel\Webhooks\PublicAddressHandler;
use FusionStack\Laravel\Webhooks\Signer;
use FusionStack\Laravel\Webhooks\WebhookDelivery;
use FusionStack\Laravel\Webhooks\WebhookEndpoint;
use FusionStack\Laravel\Webhooks\WebhookEndpointDisabled;
use FusionStack\Laravel\Webhooks\WebhookEvent;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

final class OrderShipped extends WebhookEvent
{
    public string $type = 'order.shipped';

    public array $include = ['customer'];

    public function __construct(public Order $order, public ?Model $team = null) {}

    public function resource(): JsonApiResource
    {
        return new OrderResource($this->order);
    }

    public function owner(): ?Model
    {
        return $this->team;
    }
}

/** Renames `status` to `state` in order.shipped webhooks only, by the webhook's route name. */
final class RenameShippedStatus extends VersionChange
{
    public array $resources = ['webhooks.order.shipped'];

    public function transformResponse(array $document, ResponseContext $context): array
    {
        return $this->renameAttribute($document, 'status', 'state');
    }
}

/*
 * 2026-01-01  oldest: orders call total `amount`, customers are `clients` and an order's customer is its `buyer`
 * 2026-06-01  latest
 */
beforeEach(function (): void {
    // Endpoint secrets are encrypted with the application key.
    config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
    config(['api.versions' => [
        'enabled' => true,
        'latest' => '2026-06-01',
        'changes' => ['2026-01-01' => [], '2026-06-01' => [RenameOrderAmountToTotal::class, RenameClientsToCustomers::class]],
    ]]);
    $this->artisan('migrate')->run();

    Schema::create('customers', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->timestamps();
    });
    Schema::create('orders', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('customer_id');
        $table->string('reference');
        $table->string('status');
        $table->integer('total');
        $table->timestamps();
    });
    Customer::query()->create(['name' => 'Ada']);
    $this->order = Order::query()->create(['customer_id' => 1, 'reference' => 'ORD-1', 'status' => 'shipped', 'total' => 300]);

    Http::fake(['*' => Http::response('', 200)]);
});

/** @return array<string, ClientRequest> Each request sent, by URL. */
function sentWebhooks(): array
{
    return collect(Http::recorded())->mapWithKeys(fn (array $pair): array => [$pair[0]->url() => $pair[0]])->all();
}

/** Queue jobs in the database, so they can wait for their delay and run with queue:work. */
function useDatabaseQueue(): void
{
    config(['queue.default' => 'database']);
    Schema::create('jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
}

/** Seconds until the next queued job is due, or null when the queue is empty. */
function nextJobIn(): ?int
{
    $at = DB::table('jobs')->min('available_at');

    return $at === null ? null : (int) $at - now()->getTimestamp();
}

it('sends each subscribed endpoint the event in its own version, signed with its secret', function (): void {
    $latest = WebhookEndpoint::register('https://latest.test/hooks', ['order.*']);
    $old = WebhookEndpoint::register('https://old.test/hooks', ['order.shipped'], '2026-01-01');
    WebhookEndpoint::register('https://customers.test/hooks', ['customer.*']);
    WebhookEndpoint::register('https://inactive.test/hooks')->update(['active' => false]);

    $deliveries = OrderShipped::dispatch($this->order);
    $sent = sentWebhooks();

    expect($deliveries)->toHaveCount(2)
        ->and(array_keys($sent))->toEqualCanonicalizing(['https://latest.test/hooks', 'https://old.test/hooks']);

    $latestBody = json_decode($sent['https://latest.test/hooks']->body(), true);
    $oldBody = json_decode($sent['https://old.test/hooks']->body(), true);

    expect($latestBody)->toMatchArray(['type' => 'order.shipped', 'api_version' => '2026-06-01'])
        ->and($latestBody['id'])->toStartWith('evt_')
        ->and($latestBody['data'])->toMatchArray(['type' => 'orders', 'id' => '1'])
        ->and($latestBody['data']['attributes'])->toMatchArray(['total' => 300])
        ->and($latestBody['included'][0])->toMatchArray(['type' => 'customers', 'id' => '1'])
        // The same event, in the old version's shape.
        ->and($oldBody)->toMatchArray(['id' => $latestBody['id'], 'type' => 'order.shipped', 'api_version' => '2026-01-01', 'created_at' => $latestBody['created_at']])
        ->and($oldBody['data']['attributes'])->toMatchArray(['amount' => 300])->not->toHaveKey('total')
        ->and(array_keys($oldBody['data']['relationships']))->toBe(['buyer'])
        ->and($oldBody['included'][0]['type'])->toBe('clients');

    foreach ([[$latest, 'https://latest.test/hooks'], [$old, 'https://old.test/hooks']] as [$endpoint, $url]) {
        $request = $sent[$url];

        expect(Signer::verify($request->body(), $request->header(Signer::HEADER)[0], $endpoint->secret))->toBeTrue()
            // Each endpoint has its own secret.
            ->and(Signer::verify($request->body(), $request->header(Signer::HEADER)[0], $endpoint === $latest ? $old->secret : $latest->secret))->toBeFalse()
            ->and($request->header('Webhook-Id'))->toBe([$latestBody['id']])
            ->and($request->header('Content-Type'))->toBe(['application/json']);
    }

    $delivery = WebhookDelivery::query()->where('webhook_endpoint_id', $old->id)->sole();

    expect($delivery->only(['event_id', 'event_type', 'status', 'attempts', 'response_status', 'error']))->toBe([
        'event_id' => $latestBody['id'],
        'event_type' => 'order.shipped',
        'status' => 'delivered',
        'attempts' => 1,
        'response_status' => 200,
        'error' => null,
    ])
        ->and($delivery->duration_ms)->toBeInt()
        ->and($delivery->delivered_at)->not->toBeNull()
        // Stored in the latest shape: the version is applied when it is sent.
        ->and($delivery->payload['data']['attributes'])->toHaveKey('total')
        ->and($delivery->payload)->not->toHaveKey('api_version');
});

it('records failed deliveries', function (): void {
    Http::swap(new HttpFactory); // Drop the catch-all stub from beforeEach, which would match first.
    Http::fake([
        'https://broken.test/*' => Http::response('nope', 500),
        'https://down.test/*' => fn () => throw new ConnectionException('Could not resolve host: down.test'),
    ]);
    $broken = WebhookEndpoint::register('https://broken.test/hooks');
    $down = WebhookEndpoint::register('https://down.test/hooks');

    OrderShipped::dispatch($this->order);

    expect($broken->deliveries()->sole()->only(['status', 'attempts', 'response_status', 'error', 'delivered_at']))->toBe([
        'status' => 'failed', 'attempts' => 1, 'response_status' => 500, 'error' => 'The endpoint responded with 500.', 'delivered_at' => null,
    ])
        ->and($down->deliveries()->sole()->only(['status', 'attempts', 'response_status', 'error']))->toBe([
            'status' => 'failed', 'attempts' => 1, 'response_status' => null, 'error' => 'Could not resolve host: down.test',
        ]);
});

it('does not follow redirects', function (): void {
    Http::swap(new HttpFactory);
    Http::fake([
        'https://moved.test/*' => Http::response('', 307, ['Location' => 'http://169.254.169.254/latest/meta-data']),
        '*' => Http::response('', 200),
    ]);
    $endpoint = WebhookEndpoint::register('https://moved.test/hooks');

    OrderShipped::dispatch($this->order);

    expect(array_keys(sentWebhooks()))->toBe(['https://moved.test/hooks'])
        ->and($endpoint->deliveries()->sole()->only(['status', 'response_status', 'error']))->toBe([
            'status' => 'failed', 'response_status' => 307, 'error' => 'The endpoint responded with 307.',
        ]);
});

it('does not send to hosts that are not on the public internet', function (string $url, string $host): void {
    Http::swap(new HttpFactory); // No fake: the request goes as far as the package lets it.
    $endpoint = WebhookEndpoint::register($url);

    OrderShipped::dispatch($this->order);

    expect($endpoint->deliveries()->sole()->only(['status', 'response_status', 'error']))->toBe([
        'status' => 'failed', 'response_status' => null, 'error' => "The endpoint's host [{$host}] is not on the public internet, so the webhook was not sent.",
    ]);
})->with([
    'loopback' => ['http://127.0.0.1:9/hooks', '127.0.0.1'],
    'loopback as a number' => ['http://2130706433:9/hooks', '2130706433'],
    'IPv6 loopback' => ['http://[::1]:9/hooks', '::1'],
    'a name for loopback' => ['http://localhost:9/hooks', 'localhost'],
    'cloud metadata' => ['http://169.254.169.254/latest/meta-data', '169.254.169.254'],
    'private network' => ['https://10.0.0.5/hooks', '10.0.0.5'],
]);

it('sends to private addresses when they are allowed', function (): void {
    config(['api.webhooks.allow_private_addresses' => true]);
    Http::swap(new HttpFactory);
    // Nothing listens on the discard port, so the error shows the connection was attempted.
    $endpoint = WebhookEndpoint::register('http://127.0.0.1:9/hooks');

    OrderShipped::dispatch($this->order);

    expect($endpoint->deliveries()->sole()->error)->toBeString()->not->toContain('public internet');
});

it('connects only to the addresses it checked', function (): void {
    $sent = [];
    $send = function ($request, array $options) use (&$sent): FulfilledPromise {
        $sent[] = $options['curl'][CURLOPT_RESOLVE] ?? null;

        return new FulfilledPromise(new PsrResponse(204));
    };
    $handler = fn (array $addresses): PublicAddressHandler => new PublicAddressHandler($send, fn (string $host): array => $addresses);
    $request = new PsrRequest('POST', 'https://hooks.example.com/orders');

    $handler(['93.184.216.34', '2606:4700:4700::1111'])($request, [])->wait();
    $handler(['93.184.216.34'])(new PsrRequest('POST', 'http://hooks.example.com:8080/orders'), [])->wait();

    // A name that resolves to a private address among public ones, or to nothing, is refused.
    expect(fn () => $handler(['93.184.216.34', '10.0.0.5'])($request, []))->toThrow(ConnectException::class, 'is not on the public internet')
        ->and(fn () => $handler([])($request, []))->toThrow(ConnectException::class, 'could not be resolved')
        ->and($sent)->toBe([
            ['hooks.example.com:443:93.184.216.34,2606:4700:4700::1111'],
            ['hooks.example.com:8080:93.184.216.34'],
        ]);
});

it('tells public addresses from private ones', function (): void {
    /** @var array{public: list<string>, private: list<string>} $addresses */
    $addresses = json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/webhook-addresses.json'), true);

    expect(array_filter($addresses['public'], fn (string $address): bool => ! PublicAddressHandler::isPublic($address)))->toBe([])
        ->and(array_filter($addresses['private'], PublicAddressHandler::isPublic(...)))->toBe([])
        ->and(PublicAddressHandler::isPublic('not an address'))->toBeFalse();
});

it('sends events with an owner only to that owner\'s endpoints', function (): void {
    $ada = Customer::query()->find(1);
    $grace = Customer::query()->create(['name' => 'Grace']);
    WebhookEndpoint::register('https://ada.test/hooks', attributes: ['owner_type' => $ada->getMorphClass(), 'owner_id' => $ada->id]);
    WebhookEndpoint::register('https://grace.test/hooks', attributes: ['owner_type' => $grace->getMorphClass(), 'owner_id' => $grace->id]);
    WebhookEndpoint::register('https://everyone.test/hooks');

    OrderShipped::dispatch($this->order, $ada);
    expect(array_keys(sentWebhooks()))->toBe(['https://ada.test/hooks']);

    OrderShipped::dispatch($this->order);
    expect(Http::recorded())->toHaveCount(4);
});

it('skips endpoints disabled before delivery, and lets changes target webhooks by event type', function (): void {
    config(['api.versions.changes.2026-06-01' => [RenameShippedStatus::class]]);
    $endpoint = WebhookEndpoint::register('https://old.test/hooks', version: '2026-01-01');
    // Queued, so the endpoint can be disabled before the job runs.
    useDatabaseQueue();

    OrderShipped::dispatch($this->order);
    $endpoint->update(['active' => false]);
    $this->artisan('queue:work', ['--once' => true])->run();

    expect(Http::recorded())->toBeEmpty()
        ->and($endpoint->deliveries()->sole()->only(['status', 'error']))->toBe(['status' => 'failed', 'error' => 'The endpoint is disabled.']);

    $endpoint->update(['active' => true]);
    OrderShipped::dispatch($this->order);
    $this->artisan('queue:work', ['--once' => true])->run();

    expect(json_decode(Http::recorded()[0][0]->body(), true)['data']['attributes'])->toHaveKey('state')->not->toHaveKey('status');
});

it('sends the latest shape without api_version while versioning is off', function (): void {
    config(['api.versions.enabled' => false]);
    $endpoint = WebhookEndpoint::register('https://plain.test/hooks');

    OrderShipped::dispatch($this->order);
    $body = json_decode(Http::recorded()[0][0]->body(), true);

    expect($endpoint->version)->toBeNull()
        ->and($body)->not->toHaveKey('api_version')
        ->and($body['data']['attributes'])->toHaveKey('total');
});

it('keeps secrets encrypted and pins new endpoints to the latest version', function (): void {
    $endpoint = WebhookEndpoint::register('https://shop.test/hooks', ['order.*']);
    $stored = DB::table('webhook_endpoints')->value('secret');

    expect($endpoint->secret)->toStartWith('whsec_')
        ->and($stored)->not->toContain($endpoint->secret)
        ->and($endpoint->fresh()->secret)->toBe($endpoint->secret)
        ->and($endpoint->version)->toBe('2026-06-01')
        ->and($endpoint->toArray())->not->toHaveKey('secret');

    $old = $endpoint->secret;
    expect($endpoint->rotateSecret())->not->toBe($old)->toStartWith('whsec_');
});

it('verifies signatures', function (): void {
    $body = '{"id":"evt_1"}';
    $header = Signer::sign($body, 'whsec_a', 1_000_000);

    expect($header)->toBe('t=1000000,v1='.hash_hmac('sha256', '1000000.'.$body, 'whsec_a'))
        ->and(Signer::verify($body, $header, 'whsec_a', now: 1_000_100))->toBeTrue()
        ->and(Signer::verify($body.' ', $header, 'whsec_a', now: 1_000_100))->toBeFalse()
        ->and(Signer::verify($body, $header, 'whsec_b', now: 1_000_100))->toBeFalse()
        // Too old, or from the future, by more than the tolerance.
        ->and(Signer::verify($body, $header, 'whsec_a', now: 1_000_301))->toBeFalse()
        ->and(Signer::verify($body, $header, 'whsec_a', now: 999_699))->toBeFalse()
        ->and(Signer::verify($body, $header, 'whsec_a', tolerance: 600, now: 1_000_500))->toBeTrue()
        // Any of several signatures, such as during a secret rotation.
        ->and(Signer::verify($body, Signer::sign($body, 'whsec_old', 1_000_000).','.explode(',', $header)[1], 'whsec_a', now: 1_000_000))->toBeTrue()
        // A timestamp changed after signing.
        ->and(Signer::verify($body, str_replace('t=1000000', 't=1000001', $header), 'whsec_a', now: 1_000_000))->toBeFalse()
        ->and(Signer::verify($body, null, 'whsec_a'))->toBeFalse()
        ->and(Signer::verify($body, 'v1='.explode('=', $header)[2], 'whsec_a', now: 1_000_000))->toBeFalse();
});

it('registers endpoints from the command', function (): void {
    $this->artisan('api:webhook:create', ['url' => 'https://shop.test/hooks', '--event' => ['order.*', 'customer.created'], '--pin' => '2026-01-01'])
        ->expectsOutputToContain('whsec_')
        ->assertSuccessful();

    expect(WebhookEndpoint::query()->sole()->only(['url', 'events', 'version', 'active']))->toBe([
        'url' => 'https://shop.test/hooks', 'events' => ['order.*', 'customer.created'], 'version' => '2026-01-01', 'active' => true,
    ]);
});

it('retries a failed delivery after each backoff delay until it succeeds', function (): void {
    config(['api.webhooks.backoff' => [60, 300, 900]]);
    useDatabaseQueue();
    Http::swap(new HttpFactory);
    Http::fake(['*' => Http::sequence()->push('', 503)->push('', 500)->push('', 200)]);
    $endpoint = WebhookEndpoint::register('https://flaky.test/hooks');
    $endpoint->forceFill(['consecutive_failures' => 2])->save();
    OrderShipped::dispatch($this->order);
    $delivery = $endpoint->deliveries()->sole();

    $this->artisan('queue:work', ['--once' => true])->run();
    expect($delivery->fresh()->only(['status', 'attempts', 'response_status', 'error']))->toBe([
        'status' => 'pending', 'attempts' => 1, 'response_status' => 503, 'error' => 'The endpoint responded with 503.',
    ])->and(nextJobIn())->toBe(60);

    $this->travel(60)->seconds();
    $this->artisan('queue:work', ['--once' => true])->run();
    expect($delivery->fresh()->only(['status', 'attempts', 'response_status']))->toBe(['status' => 'pending', 'attempts' => 2, 'response_status' => 500])
        ->and(nextJobIn())->toBe(300);

    $this->travel(300)->seconds();
    $this->artisan('queue:work', ['--once' => true])->run();
    expect($delivery->fresh()->only(['status', 'attempts', 'response_status', 'error']))->toBe([
        'status' => 'delivered', 'attempts' => 3, 'response_status' => 200, 'error' => null,
    ])
        ->and(nextJobIn())->toBeNull()
        // A success clears the endpoint's failure streak.
        ->and($endpoint->fresh()->consecutive_failures)->toBe(0)
        // Every attempt carries the same event ID, so receivers can drop duplicates.
        ->and(collect(Http::recorded())->map(fn (array $pair): array => $pair[0]->header('Webhook-Id'))->unique())->toHaveCount(1);
});

it('fails a delivery when its retries run out, and disables endpoints that keep failing', function (): void {
    config(['api.webhooks.backoff' => [10], 'api.webhooks.disable_after' => 2]);
    useDatabaseQueue();
    Http::swap(new HttpFactory);
    Http::fake(['https://dead.test/*' => Http::response('', 500), '*' => Http::response('', 200)]);
    $disabled = [];
    Event::listen(WebhookEndpointDisabled::class, function (WebhookEndpointDisabled $event) use (&$disabled): void {
        $disabled[] = $event;
    });
    $dead = WebhookEndpoint::register('https://dead.test/hooks');
    $healthy = WebhookEndpoint::register('https://healthy.test/hooks');
    $work = function (): void {
        while (($in = nextJobIn()) !== null) {
            $this->travel(max($in, 0))->seconds();
            $this->artisan('queue:work', ['--once' => true])->run();
        }
    };

    OrderShipped::dispatch($this->order);
    $work();

    expect($dead->deliveries()->sole()->only(['status', 'attempts']))->toBe(['status' => 'failed', 'attempts' => 2])
        ->and($dead->fresh()->only(['active', 'consecutive_failures']))->toBe(['active' => true, 'consecutive_failures' => 1])
        ->and($disabled)->toBeEmpty();

    OrderShipped::dispatch($this->order);
    $work();
    $dead->refresh();

    expect($dead->only(['active', 'consecutive_failures']))->toBe(['active' => false, 'consecutive_failures' => 2])
        ->and($dead->disabled_at)->not->toBeNull()
        ->and($disabled)->toHaveCount(1)
        ->and($disabled[0]->endpoint->is($dead))->toBeTrue()
        ->and($disabled[0]->delivery->is($dead->deliveries()->latest('id')->first()))->toBeTrue()
        ->and($healthy->fresh()->active)->toBeTrue();

    // Disabled endpoints get no new deliveries until they are enabled again.
    OrderShipped::dispatch($this->order);
    expect($dead->deliveries()->count())->toBe(2);

    $dead->enable();
    expect($dead->fresh()->only(['active', 'consecutive_failures', 'disabled_at']))->toBe(['active' => true, 'consecutive_failures' => 0, 'disabled_at' => null]);
});

it('tries each delivery once on the sync queue, which cannot delay retries', function (): void {
    Http::swap(new HttpFactory);
    Http::fake(['*' => Http::response('', 500)]);
    $endpoint = WebhookEndpoint::register('https://dead.test/hooks');

    OrderShipped::dispatch($this->order);

    expect(Http::recorded())->toHaveCount(1)
        ->and($endpoint->deliveries()->sole()->only(['status', 'attempts']))->toBe(['status' => 'failed', 'attempts' => 1])
        ->and($endpoint->fresh()->consecutive_failures)->toBe(1);
});

it('fails the delivery when the queue gives up on a job that threw', function (): void {
    config(['api.webhooks.disable_after' => 1]);
    $endpoint = WebhookEndpoint::register('https://shop.test/hooks', ['customer.*']);
    $delivery = $endpoint->deliveries()->create(['event_id' => 'evt_1', 'event_type' => 'order.shipped', 'payload' => [], 'status' => 'pending']);

    (new DeliverWebhook($delivery->id))->failed(new RuntimeException('Payload could not be built.'));

    expect($delivery->fresh()->only(['status', 'error']))->toBe(['status' => 'failed', 'error' => 'Payload could not be built.'])
        ->and($endpoint->fresh()->only(['active', 'consecutive_failures']))->toBe(['active' => false, 'consecutive_failures' => 1])
        ->and((new DeliverWebhook($delivery->id))->tries())->toBe(8);
});
