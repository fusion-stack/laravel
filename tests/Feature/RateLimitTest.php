<?php

declare(strict_types=1);

use FusionStack\Laravel\Auth\ApiKey;
use FusionStack\Laravel\Http\RateLimitExceeded;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    $this->artisan('migrate')->run();

    config(['api.rate_limit.tiers' => [
        'guest' => ['limit' => 2, 'per_seconds' => 60],
        'default' => ['limit' => 3, 'per_seconds' => 60],
        'partner' => ['limit' => 5, 'per_seconds' => 60],
        'internal' => ['limit' => null],
    ]]);

    Route::middleware('fusion-stack')->group(function (): void {
        Route::get('ping', fn () => ['ok' => true]);
        Route::get('missing', fn () => abort(404));
    });
});

function ping(?string $token = null, string $ip = '10.0.0.1', string $uri = 'ping'): TestResponse
{
    Auth::forgetGuards();

    return test()->withServerVariables(['REMOTE_ADDR' => $ip])
        ->getJson($uri, $token === null ? [] : ['Authorization' => "Bearer {$token}"]);
}

/** @return list<int> */
function statuses(int $count, ?string $token = null, string $ip = '10.0.0.1'): array
{
    return array_map(fn () => ping($token, $ip)->status(), range(1, $count));
}

it('counts down the limit in headers, then rejects with Retry-After', function (): void {
    [, $plain] = ApiKey::issue('Default tier');

    $first = ping($plain)->assertOk();
    expect($first->headers->get('RateLimit-Limit'))->toBe('3')
        ->and($first->headers->get('RateLimit-Remaining'))->toBe('2')
        ->and((int) $first->headers->get('RateLimit-Reset'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60);

    ping($plain);
    ping($plain)->assertOk()->assertHeader('RateLimit-Remaining', '0');

    $over = ping($plain)->assertStatus(429)
        ->assertJsonPath('errors.0.code', 'rate_limited')
        ->assertJsonPath('errors.0.meta.limit', 3)
        ->assertHeader('RateLimit-Remaining', '0');

    expect((int) $over->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60);
});

it('uses the client tier, falling back to default for unknown tiers', function (?string $tier, int $allowed): void {
    [, $plain] = ApiKey::issue('Key', attributes: ['rate_limit_tier' => $tier]);

    expect(statuses($allowed + 1, $plain))->toBe([...array_fill(0, $allowed, 200), 429]);
})->with([
    'no tier' => [null, 3],
    'partner' => ['partner', 5],
    'typo' => ['partnr', 3],
]);

it('does not limit or add headers for an unlimited tier', function (): void {
    [, $plain] = ApiKey::issue('Internal', attributes: ['rate_limit_tier' => 'internal']);

    expect(statuses(10, $plain))->toBe(array_fill(0, 10, 200));
    ping($plain)->assertHeaderMissing('RateLimit-Limit');
});

it('limits each client separately, and guests by IP address', function (): void {
    [, $ada] = ApiKey::issue('Ada');
    [, $grace] = ApiKey::issue('Grace');

    expect(statuses(4, $ada))->toBe([200, 200, 200, 429])
        ->and(statuses(1, $grace))->toBe([200], 'Another client has its own count')
        ->and(statuses(3, ip: '10.0.0.1'))->toBe([200, 200, 429], 'Guests use the guest tier')
        ->and(statuses(1, ip: '10.0.0.2'))->toBe([200], 'Another IP has its own count');
});

it('adds the headers to error responses', function (): void {
    ping(uri: 'missing')->assertNotFound()->assertHeader('RateLimit-Limit', '2')->assertHeader('RateLimit-Remaining', '1');
});

it('dispatches RateLimitExceeded', function (): void {
    Event::fake([RateLimitExceeded::class]);
    [$key, $plain] = ApiKey::issue('Ada', attributes: ['rate_limit_tier' => 'partner']);

    statuses(6, $plain);

    Event::assertDispatchedTimes(RateLimitExceeded::class, 1);
    Event::assertDispatched(RateLimitExceeded::class, fn (RateLimitExceeded $event): bool => $event->client?->id === "api_key:{$key->id}"
        && $event->tier === 'partner' && $event->limit === 5);
});

it('does nothing while switched off', function (): void {
    config(['api.rate_limit.enabled' => false]);

    expect(statuses(5))->toBe(array_fill(0, 5, 200));
    ping()->assertHeaderMissing('RateLimit-Limit');
});
