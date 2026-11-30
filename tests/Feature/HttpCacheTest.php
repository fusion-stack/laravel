<?php

declare(strict_types=1);

use FusionStack\Laravel\Tests\Fixtures\RenameFullNameToDisplayName;
use FusionStack\Laravel\Tests\Fixtures\RenameNameToFullName;
use FusionStack\Laravel\Versioning\ResponseContext;
use FusionStack\Laravel\Versioning\VersionChange;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

final class CountResponseTransforms extends VersionChange
{
    public static int $calls = 0;

    public function transformResponse(array $document, ResponseContext $context): array
    {
        self::$calls++;

        return $document;
    }
}

/*
 * 2026-01-01  customers have `name`
 * 2026-03-01  additive only
 * 2026-06-01  `name` renamed to `full_name` (latest)
 */
beforeEach(function (): void {
    config(['api.rate_limit.enabled' => false, 'api.versions' => [
        'enabled' => true,
        'latest' => '2026-06-01',
        'changes' => ['2026-01-01' => [], '2026-03-01' => [], '2026-06-01' => [RenameNameToFullName::class, CountResponseTransforms::class]],
    ]]);

    Route::middleware('fusion-stack')->group(function (): void {
        Route::get('customers/{id}', fn (string $id) => ['data' => ['type' => 'customers', 'id' => $id, 'attributes' => ['full_name' => request()->query('name', 'Ada')]]]);
        Route::get('tagged', fn () => response()->json(['ok' => true])->setEtag('v7'));
        Route::post('customers', fn () => ['ok' => true]);
        Route::get('missing', fn () => abort(404));
    });
});

function fetch(string $uri, string $version = '2026-06-01', ?string $etag = null): TestResponse
{
    return test()->getJson($uri, ['Api-Version' => $version, ...($etag === null ? [] : ['If-None-Match' => $etag])]);
}

it('answers a matching If-None-Match with an empty 304', function (): void {
    $first = fetch('customers/1')->assertOk();
    $etag = $first->headers->get('ETag');

    expect($etag)->toMatch('/\AW\/"[0-9a-f]{32}"\z/');

    $notModified = fetch('customers/1', etag: $etag)->assertStatus(304);
    expect($notModified->getContent())->toBe('')
        ->and($notModified->headers->get('ETag'))->toBe($etag)
        ->and($notModified->headers->get('Api-Version'))->toBe('2026-06-01')
        ->and($notModified->headers->get('X-Request-Id'))->toStartWith('req_');

    // Weak and strong forms, lists and * all match; a stale ETag does not.
    fetch('customers/1', etag: substr($etag, 2))->assertStatus(304);
    fetch('customers/1', etag: 'W/"stale", '.$etag)->assertStatus(304);
    fetch('customers/1', etag: '*')->assertStatus(304);
    fetch('customers/1', etag: 'W/"stale"')->assertOk()->assertJsonPath('data.attributes.full_name', 'Ada');
});

it('changes the ETag when the body changes', function (): void {
    $etag = fetch('customers/1')->headers->get('ETag');

    expect(fetch('customers/2')->headers->get('ETag'))->not->toBe($etag);
    fetch('customers/1?name=Grace', etag: $etag)->assertOk();
});

it('gives each version its own ETag, even with no change between them', function (): void {
    $old = fetch('customers/1', '2026-01-01')->assertJsonPath('data.attributes.name', 'Ada')->headers->get('ETag');
    $additive = fetch('customers/1', '2026-03-01')->headers->get('ETag');

    expect(array_unique([$old, $additive, fetch('customers/1')->headers->get('ETag')]))->toHaveCount(3);
    fetch('customers/1', '2026-01-01', $additive)->assertOk();
    fetch('customers/1', '2026-01-01', $old)->assertStatus(304);
});

it('skips the down-transform on a 304', function (): void {
    $etag = fetch('customers/1', '2026-01-01')->headers->get('ETag');
    CountResponseTransforms::$calls = 0;

    fetch('customers/1', '2026-01-01', $etag)->assertStatus(304);
    expect(CountResponseTransforms::$calls)->toBe(0);

    fetch('customers/1', '2026-01-01')->assertOk();
    expect(CountResponseTransforms::$calls)->toBe(1);
});

it('changes old clients\' ETags when a new version change is registered', function (): void {
    $old = fetch('customers/1', '2026-01-01')->headers->get('ETag');
    $latest = fetch('customers/1')->headers->get('ETag');

    // An unreleased change applies to every released version, so their responses change.
    config(['api.versions.changes.2026-12-01' => [RenameFullNameToDisplayName::class]]);

    fetch('customers/1', '2026-01-01', $old)->assertOk();
    fetch('customers/1', etag: $latest)->assertOk();
});

it('keeps an ETag the application set', function (): void {
    fetch('tagged')->assertHeader('ETag', '"v7"');
    fetch('tagged', etag: '"v7"')->assertStatus(304);
});

it('only tags successful GET responses', function (): void {
    expect(test()->postJson('customers', [], ['If-None-Match' => '*'])->assertOk()->headers->has('ETag'))->toBeFalse()
        ->and(fetch('missing', etag: '*')->assertNotFound()->headers->has('ETag'))->toBeFalse();
});

it('does nothing while switched off', function (): void {
    config(['api.http_cache.etags' => false]);

    expect(fetch('customers/1', etag: '*')->assertOk()->headers->has('ETag'))->toBeFalse();
});
