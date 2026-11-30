<?php

declare(strict_types=1);

use FusionStack\Laravel\Versioning\ApiVersion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    Route::middleware('fusion-stack')->get('version', function (Request $request) {
        $version = $request->attributes->get(ApiVersion::class);

        return ['version' => $version instanceof ApiVersion ? (string) $version : null];
    });
});

function enableVersioning(array $overrides = []): void
{
    config(['api.versions' => [
        'enabled' => true,
        'latest' => '2027-02-12.atlas',
        'default' => '2026-06-01',
        'changes' => [
            '2026-06-01' => [],
            '2027-01-15.atlas' => [],
            '2027-02-12.atlas' => [],
        ],
        'retired' => ['2025-11-01'],
        'upgrade_guide_url' => 'https://example.test/upgrade',
        ...$overrides,
    ]]);
}

it('is off by default and ignores the Api-Version header', function (): void {
    $this->getJson('version', ['Api-Version' => 'not-a-version'])
        ->assertOk()
        ->assertJsonPath('version', null)
        ->assertHeaderMissing('Api-Version');
});

it('pins requests without an Api-Version header to the default version', function (): void {
    enableVersioning();

    $this->getJson('version')
        ->assertJsonPath('version', '2026-06-01')
        ->assertHeader('Api-Version', '2026-06-01');
});

it('uses the latest version as the default when no default is set', function (): void {
    enableVersioning(['default' => null]);

    $this->getJson('version')->assertHeader('Api-Version', '2027-02-12.atlas');
});

it('resolves the version in the Api-Version header', function (string $header, string $resolved): void {
    enableVersioning();

    $this->getJson('version', ['Api-Version' => $header])
        ->assertOk()
        ->assertJsonPath('version', $resolved)
        ->assertHeader('Api-Version', $resolved);
})->with([
    'plain date' => ['2026-06-01', '2026-06-01'],
    'named version' => ['2027-01-15.atlas', '2027-01-15.atlas'],
    'date of a named version' => ['2027-01-15', '2027-01-15.atlas'],
    'latest' => ['2027-02-12.atlas', '2027-02-12.atlas'],
    'surrounding whitespace' => [' 2026-06-01 ', '2026-06-01'],
]);

it('rejects versions that are not versions of the API', function (string $header): void {
    enableVersioning();

    $this->getJson('version', ['Api-Version' => $header])
        ->assertStatus(400)
        ->assertHeaderMissing('Api-Version')
        ->assertJsonPath('errors.0.code', 'invalid_api_version')
        ->assertJsonPath('errors.0.status', '400')
        ->assertJsonPath('errors.0.meta.latest_version', '2027-02-12.atlas');
})->with([
    'unknown date' => ['2026-06-02'],
    'wrong release name' => ['2027-01-15.borealis'],
    'name on an unnamed version' => ['2026-06-01.atlas'],
    'impossible date' => ['2026-02-30'],
    'not a date' => ['latest'],
    'uppercase name' => ['2027-01-15.ATLAS'],
]);

it('returns 410 with the upgrade guide for retired versions', function (): void {
    enableVersioning();

    $this->getJson('version', ['Api-Version' => '2025-11-01'])
        ->assertStatus(410)
        ->assertJsonPath('errors.0.code', 'api_version_retired')
        ->assertJsonPath('errors.0.links.about', 'https://example.test/upgrade')
        ->assertJsonPath('errors.0.meta.latest_version', '2027-02-12.atlas');
});

it('echoes the version on error responses from the route', function (): void {
    enableVersioning();
    Route::middleware('fusion-stack')->get('fail', fn () => abort(409));

    $this->getJson('fail', ['Api-Version' => '2027-01-15'])
        ->assertStatus(409)
        ->assertHeader('Api-Version', '2027-01-15.atlas');
});
