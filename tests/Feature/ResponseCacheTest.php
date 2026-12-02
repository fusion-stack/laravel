<?php

use FusionStack\Laravel\Auth\ApiKey;
use FusionStack\Laravel\Caching\CacheResponse;
use FusionStack\Laravel\Caching\FlushesResponseCache;
use FusionStack\Laravel\Caching\ResponseCacheDriver;
use FusionStack\Laravel\Tests\Fixtures\RenameNameToFullName;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

final class CachedCustomer extends Model
{
    use FlushesResponseCache;

    protected $table = 'customers';

    protected $guarded = [];
}

/** Each action counts its runs, so a hit shows as a run that did not happen. */
final class CachedCustomerController
{
    public static int $runs = 0;

    #[CacheResponse(ttl: 60, tags: ['customers:{customer}'])]
    public function show(string $customer): array
    {
        self::$runs++;
        $model = CachedCustomer::query()->findOrFail($customer);

        return ['data' => ['type' => 'customers', 'id' => $customer, 'attributes' => ['full_name' => $model->getAttribute('full_name'), 'run' => self::$runs]]];
    }

    #[CacheResponse(ttl: 60, tags: ['customers'], shared: true)]
    public function index(): array
    {
        self::$runs++;

        return ['data' => [], 'meta' => ['run' => self::$runs]];
    }

    #[CacheResponse(ttl: 60)]
    public function missing(): never
    {
        self::$runs++;
        abort(404);
    }

    public function uncached(): array
    {
        return ['run' => ++self::$runs];
    }
}

/*
 * 2026-01-01  customers have `name`
 * 2026-06-01  `name` renamed to `full_name` (latest)
 */
beforeEach(function (): void {
    $this->artisan('migrate')->run();
    Schema::create('customers', function (Blueprint $table): void {
        $table->id();
        $table->string('full_name');
        $table->timestamps();
    });
    CachedCustomer::query()->create(['full_name' => 'Ada']);
    CachedCustomer::query()->create(['full_name' => 'Grace']);
    CachedCustomerController::$runs = 0;

    config(['api.request_id.enabled' => false, 'api.rate_limit.enabled' => false, 'api.versions' => [
        'enabled' => true,
        'latest' => '2026-06-01',
        'changes' => ['2026-01-01' => [], '2026-06-01' => [RenameNameToFullName::class]],
    ]]);

    Route::middleware('fusion-stack')->group(function (): void {
        Route::get('customers', [CachedCustomerController::class, 'index']);
        Route::get('customers/{customer}', [CachedCustomerController::class, 'show']);
        Route::get('gone', [CachedCustomerController::class, 'missing']);
        Route::get('uncached', [CachedCustomerController::class, 'uncached']);
        // A shared entry, so only the order of the middleware keeps a hit from skipping can:.
        Route::get('private', [CachedCustomerController::class, 'index'])->middleware('can:see-private');
    });
});

function cached(string $uri, string $version = '2026-06-01', ?string $token = null): TestResponse
{
    Auth::forgetGuards();

    return test()->getJson($uri, ['Api-Version' => $version, ...($token === null ? [] : ['Authorization' => "Bearer {$token}"])]);
}

it('serves a hit without running the controller', function (): void {
    cached('customers/1')->assertOk()->assertHeader('X-Response-Cache', 'miss')->assertJsonPath('data.attributes.run', 1);
    cached('customers/1')->assertOk()->assertHeader('X-Response-Cache', 'hit')->assertJsonPath('data.attributes.run', 1);

    expect(CachedCustomerController::$runs)->toBe(1);
});

it('serves every pinned version from one entry, transformed for each', function (): void {
    cached('customers/1')->assertHeader('X-Response-Cache', 'miss');

    cached('customers/1', '2026-01-01')
        ->assertHeader('X-Response-Cache', 'hit')
        ->assertExactJson(['data' => ['type' => 'customers', 'id' => '1', 'attributes' => ['name' => 'Ada', 'run' => 1]]]);
    expect(CachedCustomerController::$runs)->toBe(1);
});

it('keeps entries per query and per record', function (): void {
    cached('customers/1');
    cached('customers/2')->assertHeader('X-Response-Cache', 'miss');
    cached('customers/1?include=orders')->assertHeader('X-Response-Cache', 'miss');

    expect(CachedCustomerController::$runs)->toBe(3);
});

it('keeps entries per client unless shared', function (): void {
    [, $ada] = ApiKey::issue('Ada');
    [, $grace] = ApiKey::issue('Grace');

    cached('customers/1', token: $ada)->assertHeader('X-Response-Cache', 'miss');
    cached('customers/1', token: $grace)->assertHeader('X-Response-Cache', 'miss');
    cached('customers/1')->assertHeader('X-Response-Cache', 'miss');
    cached('customers/1', token: $ada)->assertHeader('X-Response-Cache', 'hit');

    cached('customers', token: $ada)->assertHeader('X-Response-Cache', 'miss');
    cached('customers', token: $grace)->assertHeader('X-Response-Cache', 'hit');
});

it('keeps entries per user for guards that are not in api.auth.guards', function (): void {
    $as = fn (string $user): TestResponse => $this->actingAs(new GenericUser(['id' => $user]))->getJson('customers/1', ['Api-Version' => '2026-06-01']);

    $as('ada')->assertHeader('X-Response-Cache', 'miss');
    $as('grace')->assertHeader('X-Response-Cache', 'miss')->assertJsonPath('data.attributes.run', 2);
    $as('ada')->assertHeader('X-Response-Cache', 'hit')->assertJsonPath('data.attributes.run', 1);
});

it('keeps entries per client when the query is not valid UTF-8', function (): void {
    [, $ada] = ApiKey::issue('Ada');
    [, $grace] = ApiKey::issue('Grace');

    cached('customers/1?x=%FF', token: $ada)->assertHeader('X-Response-Cache', 'miss');
    cached('customers/1?x=%FF', token: $grace)->assertHeader('X-Response-Cache', 'miss')->assertJsonPath('data.attributes.run', 2);
    cached('customers/1?x=%FF', token: $ada)->assertHeader('X-Response-Cache', 'hit')->assertJsonPath('data.attributes.run', 1);
});

it('drops entries when a model with their tag is saved or deleted', function (): void {
    cached('customers/1');
    cached('customers/2');
    cached('customers');

    CachedCustomer::query()->findOrFail(1)->update(['full_name' => 'Ada Lovelace']);

    cached('customers/1')->assertHeader('X-Response-Cache', 'miss')->assertJsonPath('data.attributes.full_name', 'Ada Lovelace');
    cached('customers/2')->assertHeader('X-Response-Cache', 'hit');
    cached('customers')->assertHeader('X-Response-Cache', 'miss');

    CachedCustomer::query()->findOrFail(2)->delete();
    cached('customers/2')->assertNotFound();
});

it('flushes tags through the driver', function (): void {
    cached('customers/1');
    app(ResponseCacheDriver::class)->flush(['customers:1']);

    cached('customers/1')->assertHeader('X-Response-Cache', 'miss');
});

it('expires entries after their TTL', function (): void {
    cached('customers/1');
    $this->travel(61)->seconds();

    cached('customers/1')->assertHeader('X-Response-Cache', 'miss');
});

it('never caches errors, writes or actions without the attribute', function (): void {
    cached('gone')->assertNotFound()->assertHeaderMissing('X-Response-Cache');
    cached('gone')->assertNotFound();
    expect(CachedCustomerController::$runs)->toBe(2);

    cached('uncached')->assertHeaderMissing('X-Response-Cache');
    test()->postJson('customers/1')->assertStatus(405);
});

it('runs route authorisation before serving a hit', function (): void {
    Gate::define('see-private', fn (?object $user): bool => $user !== null);
    [, $plain] = ApiKey::issue('Ada');

    cached('private', token: $plain)->assertOk()->assertHeader('X-Response-Cache', 'miss');
    cached('private')->assertForbidden();
});

it('does nothing while switched off', function (): void {
    config(['api.response_cache.enabled' => false]);

    cached('customers/1')->assertHeaderMissing('X-Response-Cache');
    cached('customers/1')->assertJsonPath('data.attributes.run', 2);
});
