<?php

declare(strict_types=1);

use FusionStack\Laravel\Versioning\VersionChange;
use Illuminate\Support\Facades\Route;

final class ChangelogDescribedChange extends VersionChange
{
    public string $description = 'orders.amount renamed to orders.total';
}

final class ChangelogAddCustomerOrders extends VersionChange
{
    public array $addedRoutes = ['customers.orders.*'];
}

final class ChangelogRouteChanges extends VersionChange
{
    public array $removedRoutes = ['orders.summary', 'gone.*'];

    public array $unavailableToOlderVersions = ['orders.receipt'];

    public array $legacyControllers = ['orders.invoice' => ChangelogLegacyInvoice::class];
}

final class ChangelogRenameCustomerName extends VersionChange {}

final class ChangelogUnreleasedChange extends VersionChange
{
    public string $description = 'Not out yet';
}

final class ChangelogLegacyInvoice
{
    public function __invoke(): array
    {
        return [];
    }
}

beforeEach(function (): void {
    config(['api.versions' => [
        'enabled' => true,
        'latest' => '2026-06-01.atlas',
        'changes' => [
            '2026-01-01' => [],
            '2026-06-01.atlas' => [ChangelogDescribedChange::class, ChangelogAddCustomerOrders::class, ChangelogRouteChanges::class, ChangelogRenameCustomerName::class],
            '2027-01-01' => [ChangelogUnreleasedChange::class],
        ],
        'retired' => ['2025-06-01'],
        'deprecated' => ['2026-01-01' => ['sunset' => '2099-01-01']],
        'upgrade_guide_url' => 'https://example.test/upgrade',
    ]]);

    Route::get('customers/{customer}/orders', fn () => [])->name('customers.orders.index');
    Route::post('customers/{customer}/orders', fn () => [])->name('customers.orders.store');
    Route::get('orders/{order}/summary', fn () => [])->name('orders.summary');
    Route::match(['GET', 'POST'], 'orders/{order}/receipt', fn () => [])->name('orders.receipt');
    Route::get('orders/{order}/invoice', fn () => [])->name('orders.invoice');
});

it('lists the changes of each released version, newest first', function (): void {
    $this->artisan('api:changelog')->expectsOutput(<<<'MD'
        # Changelog

        Breaking changes in each API version, newest first. Requests choose a version with the `Api-Version` header. See the [upgrade guide](https://example.test/upgrade).

        ## 2026-06-01.atlas

        _Latest, default._

        - orders.amount renamed to orders.total
        - Added GET /customers/{customer}/orders; Added POST /customers/{customer}/orders
        - Removed GET /orders/{order}/summary; Removed `gone.*`; GET /orders/{order}/receipt is unavailable to versions before 2026-06-01.atlas; POST /orders/{order}/receipt is unavailable to versions before 2026-06-01.atlas; GET /orders/{order}/invoice changed; versions before 2026-06-01.atlas keep the previous behaviour
        - Changelog Rename Customer Name

        ## 2026-01-01

        _Deprecated (sunset 2099-01-01)._

        No breaking changes.

        ## 2025-06-01

        _Retired._

        The first version.

        MD)->assertSuccessful();
});

it('includes unreleased versions when asked', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'changelog');

    $this->artisan('api:changelog', ['--unreleased' => true, '--output' => $path])->assertSuccessful();
    $markdown = (string) file_get_contents($path);
    unlink($path);

    expect($markdown)->toContain("## 2027-01-01\n\n_Unreleased._\n\n- Not out yet\n\n## 2026-06-01.atlas\n");

    $this->artisan('api:changelog')->doesntExpectOutputToContain('2027-01-01')->assertSuccessful();
});

it('explains when there are no versions', function (): void {
    config(['api.versions.latest' => null]);

    $this->artisan('api:changelog')->expectsOutputToContain('Versioning has no versions yet')->assertSuccessful();
});
