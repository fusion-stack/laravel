<?php

use FusionStack\Laravel\Auth\ApiClient;
use FusionStack\Laravel\Auth\ApiKey;
use FusionStack\Laravel\Auth\RequiresScope;
use FusionStack\Laravel\Auth\Resolvers\SanctumResolver;
use FusionStack\Laravel\Tests\Fixtures\RenameNameToFullName;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

#[RequiresScope('orders:read')]
final class ScopedOrderController
{
    public function index(Request $request): array
    {
        return ['client' => ApiClient::current($request)?->id];
    }

    #[RequiresScope('orders:write')]
    public function store(): array
    {
        return ['run' => Cache::increment('runs')];
    }
}

/** PHP does not inherit class attributes, so the package reads a base controller's itself. */
#[RequiresScope('admin')]
abstract class ScopedAdminController {}

#[RequiresScope('reports:read')]
final class ScopedAdminReportController extends ScopedAdminController
{
    public function index(): array
    {
        return ['ok' => true];
    }
}

/** A Sanctum user without Sanctum installed: the resolver only reads currentAccessToken(). */
final class FakeSanctumUser extends GenericUser
{
    public function currentAccessToken(): ?object
    {
        return $this->attributes['token'] ?? null;
    }
}

/*
 * 2026-01-01  customers have `name`
 * 2026-06-01  `name` renamed to `full_name` (latest)
 * 2025-06-01  retired
 *
 * The `firebase` guard is a fake JWT guard: `Bearer jwt:<uid>`, or an `X-Firebase-Uid` header,
 * signs in a user whose claims come from $claims, read by the default AttributeResolver.
 */
beforeEach(function (): void {
    $this->artisan('migrate')->run();

    config(['api.request_id.enabled' => false, 'api.versions' => [
        'enabled' => true,
        'latest' => '2026-06-01',
        'default' => '2026-06-01',
        'changes' => ['2026-01-01' => [], '2026-06-01' => [RenameNameToFullName::class]],
        'retired' => ['2025-06-01'],
    ]]);

    $this->claims = [];
    config(['auth.guards.firebase' => ['driver' => 'fake-jwt'], 'api.auth.guards' => ['api_key', 'sanctum', 'firebase']]);
    Auth::viaRequest('fake-jwt', function (Request $request) {
        $uid = $request->header('X-Firebase-Uid') ?? (str_starts_with((string) $request->bearerToken(), 'jwt:') ? substr((string) $request->bearerToken(), 4) : null);

        return $uid === null ? null : new GenericUser(['id' => $uid, ...$this->claims]);
    });

    Route::middleware('fusion-stack')->group(function (): void {
        Route::get('orders', [ScopedOrderController::class, 'index']);
        Route::post('orders', [ScopedOrderController::class, 'store']);
        Route::get('reports', fn () => ['ok' => true])->middleware('scope:reports:read,reports:export');
        Route::get('admin/reports', [ScopedAdminReportController::class, 'index']);
        Route::get('whoami', fn (Request $request) => [
            'client' => ApiClient::current($request)?->id,
            'user' => $request->user()?->getAuthIdentifier(),
        ]);
        Route::get('customers/1', fn () => ['data' => ['type' => 'customers', 'id' => '1', 'attributes' => ['full_name' => 'Ada']]]);
    });
});

function asKey(string $token): array
{
    return ['Authorization' => "Bearer {$token}"];
}

function getAs(string $uri, string $token, array $headers = []): TestResponse
{
    Auth::forgetGuards(); // Each real request starts with fresh guards.

    return test()->getJson($uri, [...asKey($token), ...$headers]);
}

it('authenticates API keys and records their use', function (): void {
    [$key, $plain] = ApiKey::issue('Billing', ['orders:read']);

    expect($plain)->toStartWith('fs_live_')
        ->and(ApiKey::query()->where('token_hash', $plain)->exists())->toBeFalse('Only a hash is stored');

    getAs('whoami', $plain)->assertExactJson(['client' => "api_key:{$key->id}", 'user' => $key->id]);
    expect($key->fresh()->last_used_at)->not->toBeNull();

    $key->revoke();
    getAs('whoami', $plain)->assertExactJson(['client' => null, 'user' => null]);
    getAs('whoami', 'fs_live_'.str_repeat('x', 40))->assertExactJson(['client' => null, 'user' => null]);
});

it('turns away a key from the moment it expires', function (): void {
    [$key, $plain] = ApiKey::issue('CI', expiresAt: now()->addDays(30));
    [$forever, $plainForever] = ApiKey::issue('Billing');
    $expiry = $key->fresh()->expires_at;

    expect($forever->fresh()->expires_at)->toBeNull();

    $this->travelTo($expiry->copy()->subSecond());
    getAs('whoami', $plain)->assertJsonPath('client', "api_key:{$key->id}");

    $this->travelTo($expiry);
    getAs('whoami', $plain)->assertExactJson(['client' => null, 'user' => null]);
    getAs('whoami', $plainForever)->assertJsonPath('client', "api_key:{$forever->id}");
});

it('turns away test keys in production, unless the application allows them', function (): void {
    [$test, $plainTest] = ApiKey::issue('Staging', test: true);
    [$live, $plainLive] = ApiKey::issue('Billing');

    expect($plainTest)->toStartWith('fs_test_');
    getAs('whoami', $plainTest)->assertJsonPath('client', "api_key:{$test->id}");

    $this->app['env'] = 'production';
    getAs('whoami', $plainTest)->assertExactJson(['client' => null, 'user' => null]);
    getAs('whoami', $plainLive)->assertJsonPath('client', "api_key:{$live->id}");

    config(['api.auth.test_keys_in_production' => true]);
    getAs('whoami', $plainTest)->assertJsonPath('client', "api_key:{$test->id}");
});

it('checks scopes from attributes and middleware', function (string $method, string $uri, array $scopes, int $status, ?string $code): void {
    [, $plain] = ApiKey::issue('Test', $scopes);
    Auth::forgetGuards();

    $response = $this->json($method, $uri, [], asKey($plain))->assertStatus($status);

    expect($response->json('errors.0.code'))->toBe($code);
})->with([
    'class scope' => ['GET', 'orders', ['orders:read'], 200, null],
    'missing class scope' => ['GET', 'orders', ['customers:read'], 403, 'insufficient_scope'],
    'method needs both: class scope only' => ['POST', 'orders', ['orders:read'], 403, 'insufficient_scope'],
    'method needs both: method scope only' => ['POST', 'orders', ['orders:write'], 403, 'insufficient_scope'],
    'method and class' => ['POST', 'orders', ['orders:read', 'orders:write'], 200, null],
    'prefix wildcard' => ['POST', 'orders', ['orders:*'], 200, null],
    'wildcard is per prefix' => ['GET', 'orders', ['order:*'], 403, 'insufficient_scope'],
    'everything' => ['GET', 'reports', ['*'], 200, null],
    'middleware needs both' => ['GET', 'reports', ['reports:read'], 403, 'insufficient_scope'],
    'middleware' => ['GET', 'reports', ['reports:read', 'reports:export'], 200, null],
    'parent class needs both: own scope only' => ['GET', 'admin/reports', ['reports:read'], 403, 'insufficient_scope'],
    'parent class needs both: parent scope only' => ['GET', 'admin/reports', ['admin'], 403, 'insufficient_scope'],
    'class and parent class' => ['GET', 'admin/reports', ['admin', 'reports:read'], 200, null],
]);

it('names the missing scope, and asks guests to authenticate', function (): void {
    [, $plain] = ApiKey::issue('Test', ['orders:read']);

    getAs('reports', $plain)->assertForbidden()->assertJsonPath('errors.0.meta.required_scope', 'reports:read');
    Auth::forgetGuards();
    $this->getJson('orders')->assertUnauthorized()->assertJsonPath('errors.0.code', 'unauthenticated');
    $this->getJson('admin/reports')->assertUnauthorized()->assertJsonPath('errors.0.code', 'unauthenticated');
});

it('resolves the version from the header, then the client pin, then the default', function (?string $pin, array $headers, int $status, ?string $attribute): void {
    [, $plain] = ApiKey::issue('Mobile app', version: $pin);

    $response = getAs('customers/1', $plain, $headers)->assertStatus($status);

    expect($response->json('data.attributes') === null ? null : array_keys($response->json('data.attributes'))[0])->toBe($attribute);
})->with([
    'pin' => ['2026-01-01', [], 200, 'name'],
    'header beats pin' => ['2026-01-01', ['Api-Version' => '2026-06-01'], 200, 'full_name'],
    'retired pin' => ['2025-06-01', [], 410, null],
    'unknown pin' => ['2024-01-01', [], 400, null],
]);

it('pins new keys to the latest version', function (): void {
    expect(ApiKey::issue('New')[0]->version)->toBe('2026-06-01');

    config(['api.versions.enabled' => false]);
    expect(ApiKey::issue('Unversioned')[0]->version)->toBeNull();
});

it('works with any guard through the attribute resolver', function (): void {
    $this->claims = ['api_scopes' => 'orders:read reports:read', 'api_version' => '2026-01-01'];

    getAs('whoami', 'jwt:uid-7')->assertExactJson(['client' => GenericUser::class.':uid-7', 'user' => 'uid-7']);
    getAs('orders', 'jwt:uid-7')->assertOk();
    getAs('reports', 'jwt:uid-7')->assertForbidden()->assertJsonPath('errors.0.meta.required_scope', 'reports:export');
    getAs('customers/1', 'jwt:uid-7')->assertJsonPath('data.attributes.name', 'Ada');
});

it('uses the first guard that authenticates the request', function (array $guards, string $winner): void {
    config(['api.auth.guards' => $guards]);
    [$key, $plain] = ApiKey::issue('Billing');
    $expected = ['firebase' => ['client' => GenericUser::class.':uid-7', 'user' => 'uid-7'], 'api_key' => ['client' => "api_key:{$key->id}", 'user' => $key->id]];

    // Both guards authenticate this request.
    getAs('whoami', $plain, ['X-Firebase-Uid' => 'uid-7'])->assertExactJson($expected[$winner]);
})->with([
    'firebase first' => [['firebase', 'api_key'], 'firebase'],
    'api_key first' => [['api_key', 'firebase'], 'api_key'],
]);

it('does nothing while client resolution is off', function (): void {
    config(['api.auth.enabled' => false]);
    [, $plain] = ApiKey::issue('Billing', ['*']);

    getAs('whoami', $plain)->assertExactJson(['client' => null, 'user' => null]);
});

it('scopes idempotency keys to the client', function (): void {
    [, $ada] = ApiKey::issue('Ada', ['orders:*']);
    [, $grace] = ApiKey::issue('Grace', ['orders:*']);
    $post = function (string $token) {
        Auth::forgetGuards();

        return $this->postJson('orders', [], [...asKey($token), 'Idempotency-Key' => 'k1'])->json('run');
    };

    expect([$post($ada), $post($grace), $post($ada)])->toBe([1, 2, 1]);
});

it('reads Sanctum token abilities as scopes', function (?object $token, array $scopes): void {
    $user = new FakeSanctumUser(['id' => 3, 'token' => $token, 'api_version' => '2026-01-01']);

    $client = app(SanctumResolver::class)->resolve($user, 'sanctum');

    expect($client->scopes)->toBe($scopes)
        ->and($client->id)->toBe(FakeSanctumUser::class.':3')
        ->and($client->version)->toBe('2026-01-01');
})->with([
    'token abilities' => [(object) ['abilities' => ['orders:read']], ['orders:read']],
    'cookie session: no token' => [null, ['*']],
]);

it('creates and pins keys from the command line', function (): void {
    $this->artisan('api:key:create', ['name' => 'CLI', '--scope' => ['orders:read'], '--pin' => '2026-01-01'])
        ->expectsOutputToContain('fs_live_')
        ->assertSuccessful();

    $key = ApiKey::query()->firstOrFail();
    expect($key->scopes)->toBe(['orders:read'])->and($key->version)->toBe('2026-01-01');

    $this->artisan('api:key:pin', ['key' => $key->id])->assertSuccessful();
    expect($key->fresh()->version)->toBe('2026-06-01');

    $this->artisan('api:key:pin', ['key' => $key->id, 'version' => '2025-06-01'])->assertFailed();
    $this->artisan('api:key:pin', ['key' => 999])->assertFailed();
});

it('creates keys that expire from the command line', function (): void {
    $this->freezeTime();

    $this->artisan('api:key:create', ['name' => 'CI', '--expires-in' => '30'])
        ->expectsOutputToContain('Expires')
        ->assertSuccessful();
    $this->artisan('api:key:create', ['name' => 'Forever'])
        ->doesntExpectOutputToContain('Expires')
        ->assertSuccessful();

    expect(ApiKey::query()->where('name', 'CI')->firstOrFail()->expires_at?->timestamp)->toBe(now()->addDays(30)->timestamp)
        ->and(ApiKey::query()->where('name', 'Forever')->firstOrFail()->expires_at)->toBeNull();

    foreach (['0', '-1', 'soon', '1.5', '36501'] as $days) {
        $this->artisan('api:key:create', ['name' => 'Wrong', '--expires-in' => $days])->assertFailed();
    }

    expect(ApiKey::query()->where('name', 'Wrong')->exists())->toBeFalse();
});
