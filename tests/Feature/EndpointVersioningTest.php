<?php

declare(strict_types=1);

use FusionStack\Laravel\Versioning\VersionChange;
use Illuminate\Support\Facades\Route;

final class AddCustomerOrdersEndpoint extends VersionChange
{
    public array $addedRoutes = ['customers.orders.*'];
}

final class RemoveOrderSummaryEndpoint extends VersionChange
{
    public array $removedRoutes = ['orders.summary'];
}

final class RetireInvoiceEndpointForOlderVersions extends VersionChange
{
    public array $unavailableToOlderVersions = ['orders.invoice'];
}

/*
 * 2026-01-01  oldest
 * 2026-06-01  adds customers.orders.*, removes orders.summary, makes orders.invoice unavailable before it
 * 2026-11-30  latest
 */
beforeEach(function (): void {
    config(['api.request_id.enabled' => false, 'api.versions' => [
        'enabled' => true,
        'latest' => '2026-11-30',
        'default' => '2026-11-30',
        'changes' => [
            '2026-01-01' => [],
            '2026-06-01.atlas' => [AddCustomerOrdersEndpoint::class, RemoveOrderSummaryEndpoint::class, RetireInvoiceEndpointForOlderVersions::class],
            '2026-11-30' => [],
        ],
        'upgrade_guide_url' => 'https://example.test/upgrade',
    ]]);

    Route::middleware('fusion-stack')->group(function (): void {
        Route::get('customers/{customer}/orders', fn () => ['ok' => true])->name('customers.orders.index');
        Route::get('orders/{order}/summary', fn () => ['ok' => true])->name('orders.summary');
        Route::get('orders/{order}/invoice', fn () => ['ok' => true])->name('orders.invoice');
        Route::get('orders/{order}', fn () => ['ok' => true])->name('orders.show');
        Route::get('unnamed', fn () => ['ok' => true]);
    });
});

it('serves each endpoint only to the versions that have it', function (string $uri, string $version, int $status, ?string $code): void {
    $response = $this->getJson($uri, ['Api-Version' => $version])->assertStatus($status);

    expect($response->json('errors.0.code'))->toBe($code);
})->with([
    'added: before' => ['customers/1/orders', '2026-01-01', 404, 'not_found'],
    'added: in the version' => ['customers/1/orders', '2026-06-01', 200, null],
    'added: after' => ['customers/1/orders', '2026-11-30', 200, null],
    'removed: before' => ['orders/1/summary', '2026-01-01', 200, null],
    'removed: in the version' => ['orders/1/summary', '2026-06-01', 404, 'not_found'],
    'removed: after' => ['orders/1/summary', '2026-11-30', 404, 'not_found'],
    'unavailable: before' => ['orders/1/invoice', '2026-01-01', 410, 'endpoint_unavailable_for_version'],
    'unavailable: in the version' => ['orders/1/invoice', '2026-06-01', 200, null],
    'unchanged endpoint' => ['orders/1', '2026-01-01', 200, null],
    'unnamed route' => ['unnamed', '2026-01-01', 200, null],
]);

it('makes a version-gated endpoint explain how to upgrade', function (): void {
    $this->getJson('orders/1/invoice', ['Api-Version' => '2026-01-01'])
        ->assertStatus(410)
        ->assertHeader('Api-Version', '2026-01-01')
        ->assertJsonPath('errors.0.detail', 'GET /orders/1/invoice is not available in API version 2026-01-01. Upgrade to 2026-06-01.atlas or later to use it.')
        ->assertJsonPath('errors.0.meta', ['minimum_version' => '2026-06-01.atlas', 'latest_version' => '2026-11-30'])
        ->assertJsonPath('errors.0.links.about', 'https://example.test/upgrade');
});

it('renders a removed route exactly like a missing one', function (): void {
    $removed = $this->getJson('orders/1/summary', ['Api-Version' => '2026-11-30'])->json('errors.0');
    $missing = $this->getJson('orders/1/nothing', ['Api-Version' => '2026-11-30'])->json('errors.0');

    expect(array_diff_key($removed, ['detail' => 0]))->toBe(array_diff_key($missing, ['detail' => 0]))
        ->and($removed['detail'])->toBe('The route orders/1/summary could not be found.');
});

it('hides routes added in an unreleased version from every client', function (): void {
    config(['api.versions.latest' => '2026-01-01', 'api.versions.default' => '2026-01-01']);

    $this->getJson('customers/1/orders')->assertNotFound();
});

it('ignores endpoint changes while versioning is off', function (): void {
    config(['api.versions.enabled' => false]);

    $this->getJson('orders/1/summary')->assertOk();
    $this->getJson('orders/1/invoice')->assertOk();
});
