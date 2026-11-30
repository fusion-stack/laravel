<?php

declare(strict_types=1);

use FusionStack\Laravel\Tests\Fixtures\RenameFullNameToDisplayName;
use FusionStack\Laravel\Tests\Fixtures\RenameNameToFullName;
use FusionStack\Laravel\Versioning\VersionChange;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/** Each action echoes which code served it and the attribute names it received. */
final class CustomerController
{
    public function store(Request $request): array
    {
        return customerDocument('current', $request);
    }

    public function show(string $customer): array
    {
        return ['data' => ['type' => 'customers', 'id' => $customer, 'attributes' => ['display_name' => 'Ada', 'served_by' => 'current']]];
    }
}

final class LegacyCustomerController
{
    public function storeBeforeJune(Request $request): array
    {
        return customerDocument('before-june', $request);
    }

    public function storeBeforeNovember(Request $request): array
    {
        return customerDocument('before-november', $request);
    }

    public function show(Request $request, string $customer): array
    {
        return ['data' => ['type' => 'customers', 'id' => $customer, 'attributes' => ['full_name' => 'Ada', 'served_by' => 'before-november']]];
    }
}

function customerDocument(string $servedBy, Request $request): array
{
    $attributes = (array) $request->input('data.attributes');

    return ['data' => ['type' => 'customers', 'id' => '1', 'attributes' => [...$attributes, 'served_by' => $servedBy, 'received' => array_keys($attributes)]]];
}

final class FreezeCustomerStoreBeforeJune extends VersionChange
{
    public array $legacyControllers = ['customers.store' => [LegacyCustomerController::class, 'storeBeforeJune']];
}

final class FreezeCustomersBeforeNovember extends VersionChange
{
    public array $legacyControllers = [
        'customers.store' => LegacyCustomerController::class.'@storeBeforeNovember',
        'customers.show' => [LegacyCustomerController::class, 'show'],
    ];
}

/*
 * 2026-01-01  customers have `name`
 * 2026-06-01  `name` renamed to `full_name`; customers.store frozen for older versions
 * 2026-11-30  `full_name` renamed to `display_name`; customers.store and customers.show frozen
 *             for older versions (latest)
 */
beforeEach(function (): void {
    config(['api.request_id.enabled' => false, 'api.versions' => [
        'enabled' => true,
        'latest' => '2026-11-30',
        'changes' => [
            '2026-01-01' => [],
            '2026-06-01' => [RenameNameToFullName::class, FreezeCustomerStoreBeforeJune::class],
            '2026-11-30' => [RenameFullNameToDisplayName::class, FreezeCustomersBeforeNovember::class],
        ],
    ]]);

    Gate::define('view-customers', fn (?GenericUser $user): bool => $user !== null);

    Route::middleware('fusion-stack')->group(function (): void {
        Route::post('customers', [CustomerController::class, 'store'])->name('customers.store');
        Route::get('customers/{customer}', [CustomerController::class, 'show'])->name('customers.show')->middleware('can:view-customers');
    });
});

it('serves older versions from the oldest frozen action, transformed only by older changes', function (string $version, string $attribute, string $servedBy): void {
    $this->postJson('customers', ['data' => ['type' => 'customers', 'attributes' => [$attribute => 'Ada']]], ['Api-Version' => $version])
        ->assertOk()
        ->assertExactJson(['data' => ['type' => 'customers', 'id' => '1', 'attributes' => [
            $attribute => 'Ada', 'served_by' => $servedBy, 'received' => [$attribute],
        ]]]);
})->with([
    'latest: the route\'s own action' => ['2026-11-30', 'display_name', 'current'],
    'frozen in 2026-11-30' => ['2026-06-01', 'full_name', 'before-november'],
    'frozen in both: the oldest wins' => ['2026-01-01', 'name', 'before-june'],
]);

it('passes route parameters to the frozen action and applies the changes older than the freeze', function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));

    $this->getJson('customers/7', ['Api-Version' => '2026-01-01'])
        ->assertOk()
        ->assertExactJson(['data' => ['type' => 'customers', 'id' => '7', 'attributes' => ['name' => 'Ada', 'served_by' => 'before-november']]]);

    $this->getJson('customers/7', ['Api-Version' => '2026-11-30'])
        ->assertOk()
        ->assertJsonPath('data.attributes.served_by', 'current');
});

it('authorises the route before the frozen action runs', function (): void {
    $this->getJson('customers/7', ['Api-Version' => '2026-01-01'])->assertForbidden();
});
