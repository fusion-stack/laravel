<?php

declare(strict_types=1);

use FusionStack\Laravel\Tests\Fixtures\RenameChainStep;
use Illuminate\Support\Facades\Route;

/*
 * The cost of versioning: a client pinned to the oldest of 21 versions gets a 100-item collection
 * through 20 version changes; one on the latest version gets it through none. The difference must
 * stay under 5 ms. Run with composer bench, which CI does; composer test leaves it out, as timing
 * on a busy machine is noisy.
 */
const CHAIN_LENGTH = 20;
const CHAIN_BUDGET_MS = 5.0;

beforeEach(function (): void {
    $dates = array_map(fn (int $day): string => date('Y-m-d', strtotime("2026-01-01 +{$day} days")), range(0, CHAIN_LENGTH));
    $changes = ['2026-01-01' => []];

    foreach (array_slice($dates, 1) as $date) {
        $changes[$date] = [RenameChainStep::class];
    }

    config(['api.versions' => ['enabled' => true, 'latest' => end($dates), 'default' => end($dates), 'changes' => $changes]]);
    // Hundreds of requests from one guest would be rate limited after 60.
    config(['api.rate_limit.tiers.guest.limit' => null]);

    Route::middleware('fusion-stack')->get('items', fn () => response()->json([
        'data' => array_map(fn (int $id): array => [
            'type' => 'items',
            'id' => (string) $id,
            'attributes' => [
                'step_'.CHAIN_LENGTH => "Item {$id}",
                'sku' => sprintf('SKU-%05d', $id),
                'price_cents' => $id * 125,
                'currency' => 'GBP',
                'in_stock' => $id % 3 !== 0,
                'tags' => ['new', 'sale'],
                'created_at' => '2026-11-30T12:00:00Z',
                'updated_at' => '2026-11-30T12:00:00Z',
            ],
            'relationships' => ['category' => ['data' => ['type' => 'categories', 'id' => (string) ($id % 7)]]],
        ], range(1, 100)),
    ]));
});

/** The median time in ms to fetch the items as the given version, over many requests. */
function medianMs(string $version, int $runs = 40): float
{
    $times = [];

    for ($i = 0; $i < $runs; $i++) {
        $start = hrtime(true);
        $response = test()->getJson('items', ['Api-Version' => $version]);
        $times[] = (hrtime(true) - $start) / 1e6;
        $response->assertOk();
    }

    sort($times);

    return $times[intdiv($runs, 2)];
}

it('adds under 5 ms for a chain of 20 version changes on a 100-item collection', function (): void {
    $latest = config('api.versions.latest');

    // The chain must really run: the oldest version sees step_0, the latest step_20.
    $names = fn (string $version): array => array_unique(array_map(
        fn (array $item): string => (string) array_key_first($item['attributes']),
        $this->getJson('items', ['Api-Version' => $version])->json('data'),
    ));

    expect($names('2026-01-01'))->toBe(['step_0'])
        ->and($names($latest))->toBe(['step_'.CHAIN_LENGTH]);

    // Warm up both paths, then measure them interleaved, so drift affects both alike.
    medianMs('2026-01-01', 5);
    medianMs($latest, 5);

    $oldest = $current = [];

    for ($round = 0; $round < 5; $round++) {
        $oldest[] = medianMs('2026-01-01');
        $current[] = medianMs($latest);
    }

    sort($oldest);
    sort($current);
    $added = $oldest[2] - $current[2];

    fwrite(STDERR, sprintf("\n  %d version changes on 100 items: %.2f ms on the oldest version, %.2f ms on the latest, %.2f ms added (budget %.1f ms)\n", CHAIN_LENGTH, $oldest[2], $current[2], $added, CHAIN_BUDGET_MS));

    expect($added)->toBeLessThan(CHAIN_BUDGET_MS);
})->group('benchmark');
