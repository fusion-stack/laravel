<?php

declare(strict_types=1);

use FusionStack\Laravel\Auth\ApiKey;
use FusionStack\Laravel\Versioning\RecordVersionUsage;
use FusionStack\Laravel\Versioning\VersionUsage;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/*
 * 2026-01-01  deprecated: sunset 2027-06-01, brownout 2027-05-04 14:00 to 15:00 UTC
 * 2026-06-01  default
 * 2026-11-30  latest
 */
beforeEach(function (): void {
    $this->artisan('migrate')->run();
    $this->travelTo('2026-12-10 09:00:00');

    config(['api.request_id.enabled' => false, 'api.rate_limit.enabled' => false, 'api.versions' => [
        'enabled' => true,
        'latest' => '2026-11-30',
        'default' => '2026-06-01',
        'changes' => ['2026-01-01' => [], '2026-06-01' => [], '2026-11-30' => []],
        'deprecated' => ['2026-01-01' => [
            'sunset' => '2027-06-01',
            'brownouts' => [['start' => '2027-05-04 14:00', 'end' => '2027-05-04 15:00']],
        ]],
        'track_usage' => true,
        'changelog_url' => 'https://example.test/changelog',
    ]]);

    Route::middleware('fusion-stack')->group(function (): void {
        Route::get('ping', fn () => ['ok' => true]);
        Route::get('missing', fn () => abort(404));
    });
});

function at(string $version, string $uri = 'ping', ?string $token = null): TestResponse
{
    Auth::forgetGuards();

    return test()->getJson($uri, ['Api-Version' => $version, ...($token === null ? [] : ['Authorization' => "Bearer {$token}"])]);
}

it('marks responses for deprecated versions, errors included', function (string $uri, int $status): void {
    at('2026-01-01', $uri)->assertStatus($status)
        // Deprecated when 2026-06-01 replaced it.
        ->assertHeader('Deprecation', '@'.strtotime('2026-06-01 00:00:00 UTC'))
        ->assertHeader('Sunset', 'Tue, 01 Jun 2027 00:00:00 GMT')
        ->assertHeader('Link', '<https://example.test/changelog>; rel="deprecation"; type="text/html"');
})->with([['ping', 200], ['missing', 404]]);

it('leaves current versions unmarked', function (string $version): void {
    at($version)->assertOk()->assertHeaderMissing('Deprecation')->assertHeaderMissing('Sunset');
})->with(['2026-06-01', '2026-11-30']);

it('deprecates versions outside the keep window from the release that replaced them', function (): void {
    config(['api.versions.deprecated' => [], 'api.versions.keep' => 1]);

    at('2026-01-01')->assertHeader('Deprecation', '@'.strtotime('2026-06-01 UTC'))->assertHeaderMissing('Sunset');
    at('2026-06-01')->assertHeader('Deprecation', '@'.strtotime('2026-11-30 UTC'));
    at('2026-11-30')->assertHeaderMissing('Deprecation');
});

it('retires a version at its sunset', function (): void {
    $this->travelTo('2027-05-31 23:59:59');
    at('2026-01-01')->assertOk();

    $this->travelTo('2027-06-01 00:00:00');
    at('2026-01-01')->assertStatus(410)->assertJsonPath('errors.0.code', 'api_version_retired');
    at('2026-06-01')->assertOk();
});

it('switches a deprecated version off during a brownout', function (): void {
    $this->travelTo('2027-05-04 14:20:00');

    at('2026-01-01')->assertStatus(410)
        ->assertJsonPath('errors.0.code', 'api_version_brownout')
        ->assertJsonPath('errors.0.meta.brownout_ends_at', '2027-05-04T15:00:00+00:00')
        ->assertJsonPath('errors.0.meta.sunset', '2027-06-01T00:00:00+00:00')
        ->assertHeader('Retry-After', '2400');
    at('2026-06-01')->assertOk();

    $this->travelTo('2027-05-04 15:00:00');
    at('2026-01-01')->assertOk();
});

it('records each client version once a day, on a queue', function (): void {
    Queue::fake();
    [$key, $plain] = ApiKey::issue('Billing', version: '2026-01-01');

    at('2026-01-01', token: $plain);
    at('2026-01-01', token: $plain);
    at('2026-11-30', token: $plain);
    at('2026-01-01');

    Queue::assertPushed(RecordVersionUsage::class, 2);
    Queue::assertPushed(RecordVersionUsage::class, fn (RecordVersionUsage $job): bool => $job->clientId === "api_key:{$key->id}"
        && $job->version === '2026-01-01' && $job->date === '2026-12-10');

    $this->travelTo('2026-12-11 00:00:01');
    at('2026-01-01', token: $plain);
    Queue::assertPushed(RecordVersionUsage::class, 3);
});

it('does not record usage when tracking is off', function (): void {
    Queue::fake();
    config(['api.versions.track_usage' => false]);
    [, $plain] = ApiKey::issue('Billing');

    at('2026-01-01', token: $plain)->assertOk();

    Queue::assertNothingPushed();
});

it('shows which clients use which versions', function (): void {
    [$billing, $billingToken] = ApiKey::issue('Billing');
    [$mobile, $mobileToken] = ApiKey::issue('Mobile app');

    at('2026-01-01', token: $billingToken);
    $this->travelTo('2026-12-12 09:00:00');
    at('2026-01-01', token: $billingToken);
    at('2026-11-30', token: $mobileToken);

    expect(DB::table(VersionUsage::TABLE)->count())->toBe(3);

    $this->artisan('api:version:usage')
        ->expectsTable(['Version', 'Status', 'Client', 'Last used', 'Days used'], [
            ['2026-01-01', 'deprecated (sunset 2027-06-01)', "api_key:{$billing->id} (Billing)", '2026-12-12', '2'],
            ['2026-11-30', 'latest', "api_key:{$mobile->id} (Mobile app)", '2026-12-12', '1'],
        ])
        ->assertSuccessful();

    $this->artisan('api:version:usage', ['version' => '2026-06-01'])->expectsOutputToContain('No client used version 2026-06-01')->assertSuccessful();
    $this->artisan('api:version:usage', ['--days' => 1])->expectsOutputToContain("api_key:{$billing->id}")->assertSuccessful();
    $this->travelTo('2027-02-01');
    $this->artisan('api:version:usage')->expectsOutputToContain('No client used the API in the last 30 days')->assertSuccessful();
});
