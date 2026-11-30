<?php

declare(strict_types=1);

use FusionStack\Laravel\Tests\Fixtures\RenameBasketQtyToQuantity;
use FusionStack\Laravel\Tests\Fixtures\RenameFullNameToDisplayName;
use FusionStack\Laravel\Tests\Fixtures\RenameNameToFullName;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
 * Version history used here:
 *   2026-01-01  customers have `name`
 *   2026-06-01  `name` renamed to `full_name`
 *   2026-11-30  `full_name` renamed to `display_name` (latest)
 */
beforeEach(function (): void {
    config(['api.request_id.enabled' => false, 'api.versions' => [
        'enabled' => true,
        'latest' => '2026-11-30',
        'default' => '2026-01-01',
        'changes' => [
            '2026-01-01' => [],
            '2026-06-01' => [RenameNameToFullName::class],
            '2026-11-30' => [RenameFullNameToDisplayName::class, RenameBasketQtyToQuantity::class],
        ],
    ]]);

    // Controllers speak only the latest version: they read and write `display_name`.
    Route::middleware('fusion-stack')->post('customers', fn (Request $request) => $request->validate(['data.attributes.display_name' => 'required']) ? response()->json([
        'data' => [
            'type' => 'customers',
            'id' => '1',
            'attributes' => ['display_name' => $request->input('data.attributes.display_name'), 'received' => array_keys((array) $request->input('data.attributes'))],
        ],
        'included' => [['type' => 'orders', 'id' => '5', 'attributes' => ['display_name' => 'order label']]],
    ], 201) : null);

    Route::middleware('fusion-stack')->post('baskets/{basket}/recalculate', fn (Request $request) => [
        'quantity' => $request->validate(['quantity' => 'required|integer'])['quantity'],
    ])->name('baskets.recalculate');

    Route::middleware('fusion-stack')->get('empty', fn () => response()->json([
        'data' => ['type' => 'customers', 'id' => '1', 'attributes' => ['display_name' => 'Ada', 'tags' => new stdClass], 'meta' => new stdClass],
    ]));
});

function customerPayload(string $attribute): array
{
    return ['data' => ['type' => 'customers', 'attributes' => [$attribute => 'Ada']]];
}

it('migrates requests up and responses down through every newer version', function (string $version, string $attribute): void {
    $response = $this->postJson('customers', customerPayload($attribute), ['Api-Version' => $version])->assertCreated();

    expect($response->json('data.attributes'))->toBe([$attribute => 'Ada', 'received' => ['display_name']])
        ->and($response->json('included.0.attributes'))->toBe(['display_name' => 'order label'], 'Other types are untouched');
})->with([
    'oldest version, two changes' => ['2026-01-01', 'name'],
    'middle version, one change' => ['2026-06-01', 'full_name'],
    'latest version, no changes' => ['2026-11-30', 'display_name'],
]);

it('matches changes to plain JSON action endpoints by route name', function (string $version, string $key): void {
    $this->postJson('baskets/7/recalculate', [$key => 3], ['Api-Version' => $version])
        ->assertExactJson([$key => 3]);
})->with([
    'old' => ['2026-06-01', 'qty'],
    'latest' => ['2026-11-30', 'quantity'],
]);

it('keeps empty JSON objects as objects', function (): void {
    $response = $this->getJson('empty', ['Api-Version' => '2026-01-01']);

    expect($response->getContent())->toBe('{"data":{"type":"customers","id":"1","attributes":{"name":"Ada","tags":{}},"meta":{}}}');
});

it('does not transform while versioning is off', function (): void {
    config(['api.versions.enabled' => false]);

    // `name` is not renamed, so the latest-version validation rejects it under the latest name.
    $this->postJson('customers', customerPayload('name'))
        ->assertStatus(422)
        ->assertJsonPath('errors.0.source.pointer', '/data/attributes/display_name');
});

it('rejects change classes that are not version changes', function (): void {
    config(['api.versions.changes.2026-06-01' => [stdClass::class]]);

    $this->withoutExceptionHandling();
    $this->getJson('empty');
})->throws(InvalidArgumentException::class, 'is not a FusionStack\Laravel\Versioning\VersionChange class');

it('applies unreleased changes to every released version but does not resolve them', function (): void {
    config(['api.versions.latest' => '2026-06-01']);

    // 2026-11-30 is now unreleased: the code speaks display_name, released clients see full_name.
    $this->postJson('customers', customerPayload('full_name'), ['Api-Version' => '2026-06-01'])
        ->assertJsonPath('data.attributes.full_name', 'Ada');
    $this->postJson('customers', customerPayload('display_name'), ['Api-Version' => '2026-11-30'])
        ->assertStatus(400)
        ->assertJsonPath('errors.0.code', 'invalid_api_version');
});

it('points validation errors at the field name of the client\'s version', function (string $version, string $pointer): void {
    $this->postJson('customers', ['data' => ['type' => 'customers', 'attributes' => ['email' => 'a@example.test']]], ['Api-Version' => $version])
        ->assertStatus(422)
        ->assertJsonPath('errors.0.source.pointer', $pointer);
})->with([
    'oldest version, through two renames' => ['2026-01-01', '/data/attributes/name'],
    'middle version' => ['2026-06-01', '/data/attributes/full_name'],
    'latest version' => ['2026-11-30', '/data/attributes/display_name'],
]);

it('points validation errors on plain JSON action endpoints at the old key', function (): void {
    $this->postJson('baskets/7/recalculate', [], ['Api-Version' => '2026-06-01'])
        ->assertStatus(422)
        ->assertJsonPath('errors.0.source.pointer', '/qty');
});
