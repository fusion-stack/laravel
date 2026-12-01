<?php

declare(strict_types=1);

use FusionStack\Laravel\Auth\ApiClient;
use FusionStack\Laravel\Auth\ApiKey;
use FusionStack\Laravel\Http\Middleware\RequestId;
use FusionStack\Laravel\Tests\Fixtures\RenameNameToFullName;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\OctaneServiceProvider;
use Laravel\Octane\Testing\Fakes\FakeClient;
use Laravel\Octane\Testing\Fakes\FakeWorker;
use Symfony\Component\HttpFoundation\Response;

/*
 * Octane boots the application once and serves every request from a clone of it, so state a
 * request leaves in a singleton, a static or a long-lived object reaches the next one. These run
 * requests one after another through Octane's own worker, as a server would.
 *
 * 2026-01-01  customers have `name`
 * 2026-06-01  `name` renamed to `full_name` (latest and default)
 */
beforeEach(function (): void {
    $this->artisan('migrate')->run();
    $this->app->register(OctaneServiceProvider::class);

    config(['api.versions' => [
        'enabled' => true,
        'latest' => '2026-06-01',
        'default' => '2026-06-01',
        'changes' => ['2026-01-01' => [], '2026-06-01' => [RenameNameToFullName::class]],
    ]]);

    Route::middleware('fusion-stack')->get('customers/1', fn (Request $request) => ['data' => [
        'type' => 'customers',
        'id' => '1',
        'attributes' => ['full_name' => 'Ada', 'client' => ApiClient::current($request)?->id],
    ]]);
});

/**
 * Serve the requests through one Octane worker, in order.
 *
 * @param  list<Request>  $requests
 * @return list<Response>
 */
function serveWithOctane(Application $app, array $requests): array
{
    // The worker boots the test's application rather than one from bootstrap/app.php.
    $factory = new class($app) extends ApplicationFactory
    {
        public function __construct(private readonly Application $app) {}

        public function createApplication(array $initialInstances = []): Application
        {
            foreach ($initialInstances as $key => $value) {
                $this->app->instance($key, $value);
            }

            return $this->app;
        }
    };

    $worker = new FakeWorker($factory, $client = new FakeClient($requests));
    $worker->boot();
    $worker->run();

    expect($client->errors)->toBe([]);

    return $client->responses;
}

function customerRequest(array $headers = []): Request
{
    $server = ['HTTP_ACCEPT' => 'application/vnd.api+json'];

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return Request::create('/customers/1', server: $server);
}

it('does not carry the client, its version or the request ID into the next request', function (): void {
    [$old, $plainOld] = ApiKey::issue('Pinned to 2026-01-01', version: '2026-01-01');
    [$new, $plainNew] = ApiKey::issue('Latest');

    $responses = serveWithOctane($this->app, [
        customerRequest(['Authorization' => "Bearer {$plainOld}", RequestId::HEADER => 'req_first']),
        customerRequest(),
        customerRequest(['Authorization' => "Bearer {$plainNew}"]),
        customerRequest(['Api-Version' => '2026-01-01']),
    ]);

    $bodies = array_map(fn (Response $response): mixed => json_decode((string) $response->getContent(), true)['data']['attributes'] ?? null, $responses);

    expect(array_map(fn (Response $response): int => $response->getStatusCode(), $responses))->toBe([200, 200, 200, 200])
        ->and($bodies)->toBe([
            ['name' => 'Ada', 'client' => "api_key:{$old->id}"],
            ['full_name' => 'Ada', 'client' => null],
            ['full_name' => 'Ada', 'client' => "api_key:{$new->id}"],
            ['name' => 'Ada', 'client' => null],
        ]);

    $ids = array_map(fn (Response $response): ?string => $response->headers->get(RequestId::HEADER), $responses);
    expect($ids[0])->toBe('req_first')
        ->and(array_unique($ids))->toHaveCount(4);
});
