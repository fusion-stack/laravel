<?php

declare(strict_types=1);

use FusionStack\Laravel\Http\ApiRequest;
use FusionStack\Laravel\Http\ApiResponse;
use FusionStack\Laravel\Tests\Fixtures\RenameBasketQtyToQuantity;
use Illuminate\Support\Facades\Route;

final class RecalculateBasketRequest extends ApiRequest
{
    public function rules(): array
    {
        return ['quantity' => ['required', 'integer', 'min:1']];
    }
}

/*
 * 2026-01-01  baskets take `qty`
 * 2026-11-30  `qty` renamed to `quantity` (latest)
 */
beforeEach(function (): void {
    config(['api.request_id.enabled' => false, 'api.versions' => [
        'enabled' => true,
        'latest' => '2026-11-30',
        'changes' => ['2026-01-01' => [], '2026-11-30' => [RenameBasketQtyToQuantity::class]],
    ]]);

    Route::middleware('fusion-stack')->group(function (): void {
        Route::post('baskets/{basket}/recalculate', fn (RecalculateBasketRequest $request, string $basket) => ApiResponse::accepted(
            ['quantity' => $request->validated('quantity'), 'pinned' => (string) $request->version()],
            location: "/baskets/{$basket}",
        ))->name('baskets.recalculate');
        Route::post('baskets/{basket}/touch', fn () => ApiResponse::ok())->name('baskets.touch');
        Route::delete('baskets/{basket}', fn () => ApiResponse::noContent())->name('baskets.destroy');
    });
});

it('validates action input in the latest shape and answers in the client\'s', function (string $version, string $field): void {
    $this->postJson('baskets/9/recalculate', [$field => 3], ['Api-Version' => $version])
        ->assertAccepted()
        ->assertHeader('Location', '/baskets/9')
        ->assertExactJson([$field => 3, 'pinned' => $version]);
})->with([
    'latest' => ['2026-11-30', 'quantity'],
    'older version' => ['2026-01-01', 'qty'],
]);

it('points validation errors at the client\'s field names', function (): void {
    $this->postJson('baskets/9/recalculate', ['qty' => 0], ['Api-Version' => '2026-01-01'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'validation_failed')
        ->assertJsonPath('errors.0.source', ['pointer' => '/qty']);
});

it('answers with an empty object or no content', function (): void {
    expect($this->postJson('baskets/9/touch')->assertOk()->getContent())->toBe('{}');

    $response = $this->deleteJson('baskets/9')->assertNoContent();
    expect($response->getContent())->toBe('');
});
