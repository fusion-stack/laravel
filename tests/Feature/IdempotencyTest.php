<?php

use FusionStack\Laravel\Http\ApiResponse;
use FusionStack\Laravel\Idempotency\IdempotentReplay;
use FusionStack\Laravel\Tests\Fixtures\RenameBasketQtyToQuantity;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/** An application's own authentication middleware. Laravel sorts only its own, so this one stays where it is listed. */
final class IdempotencyMemberAuth
{
    public function handle(Request $request, Closure $next): mixed
    {
        if (! Auth::guard('token')->check()) {
            abort(401, 'Not a member.');
        }

        Auth::shouldUse('token');

        return $next($request);
    }
}

/*
 * 2026-01-01  baskets take `qty`
 * 2026-11-30  `qty` renamed to `quantity` (latest)
 *
 * Each route counts its runs in the cache, so a replay is visible as a run that did not happen.
 */
beforeEach(function (): void {
    config(['api.versions' => [
        'enabled' => true,
        'latest' => '2026-11-30',
        'changes' => ['2026-01-01' => [], '2026-11-30' => [RenameBasketQtyToQuantity::class]],
    ]]);

    // Bearer tokens name the user, for the test of authentication middleware listed after the group.
    config(['auth.guards.token' => ['driver' => 'bearer-name']]);
    Auth::viaRequest('bearer-name', fn (Request $request) => $request->bearerToken() === null ? null : new GenericUser(['id' => $request->bearerToken()]));

    // Without SubstituteBindings in front, Laravel's sorting would leave auth after the group.
    Route::middleware('fusion-stack')->post('tokened', fn () => ['run' => Cache::increment('runs')])->middleware('auth:token');
    Route::middleware('fusion-stack')->post('membered', fn (Request $request) => ['member' => $request->user()?->getAuthIdentifier(), 'run' => Cache::increment('runs')])->middleware(IdempotencyMemberAuth::class);

    // SubstituteBindings first, as in Laravel's api group, so the middleware priority applies.
    Route::middleware([SubstituteBindings::class, 'fusion-stack'])->group(function (): void {
        Route::post('baskets/{basket}/recalculate', fn (Request $request, string $basket) => ApiResponse::accepted(
            ['quantity' => $request->validate(['quantity' => 'required|integer'])['quantity'], 'run' => Cache::increment('runs')],
            location: "/baskets/{$basket}",
        ))->name('baskets.recalculate');
        Route::post('baskets/{basket}/checkout', fn () => ['run' => Cache::increment('runs')])->name('baskets.checkout');
        Route::post('flaky/{status}', fn (int $status) => Cache::increment('runs') === 1 ? abort($status) : ['run' => Cache::get('runs')]);
        Route::get('baskets/{basket}', fn () => ['run' => Cache::increment('runs')]);
        // Sends the same request again while the first still holds the key.
        Route::post('nested', function (Request $request) {
            if ($request->hasHeader('X-Retry')) {
                return ['ran' => true];
            }

            $retry = Request::create('/nested', 'POST', server: ['HTTP_IDEMPOTENCY_KEY' => $request->header('Idempotency-Key'), 'HTTP_X_RETRY' => '1', 'HTTP_ACCEPT' => 'application/json']);

            return ['retry' => json_decode((string) app(Kernel::class)->handle($retry)->getContent(), true)];
        });
    });
});

function recalculate(array $body, string $key = 'key-1', array $headers = []): TestResponse
{
    return test()->postJson('baskets/7/recalculate', $body, ['Idempotency-Key' => $key, ...$headers]);
}

it('replays the stored response to a retry instead of running again', function (): void {
    Event::fake([IdempotentReplay::class]);

    $first = recalculate(['quantity' => 3])->assertAccepted();
    $retry = recalculate(['quantity' => 3])->assertAccepted();

    expect($first->headers->has('Idempotent-Replayed'))->toBeFalse()
        ->and($retry->headers->get('Idempotent-Replayed'))->toBe('true')
        ->and($retry->headers->get('Location'))->toBe('/baskets/7')
        ->and($retry->json())->toBe(['quantity' => 3, 'run' => 1])
        ->and($retry->headers->get('X-Request-Id'))->toStartWith('req_')->not->toBe($first->headers->get('X-Request-Id'));

    Event::assertDispatched(IdempotentReplay::class, fn (IdempotentReplay $event): bool => $event->key === 'key-1' && $event->status === 202);
    expect(recalculate(['quantity' => 3], 'key-2')->json('run'))->toBe(2, 'A new key runs again');
});

it('replays in the shape of the pinned version', function (): void {
    recalculate(['qty' => 3], headers: ['Api-Version' => '2026-01-01'])->assertExactJson(['qty' => 3, 'run' => 1]);

    recalculate(['qty' => 3], headers: ['Api-Version' => '2026-01-01'])
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertExactJson(['qty' => 3, 'run' => 1]);
});

it('rejects a key reused for a different request', function (array $body, array $headers): void {
    recalculate(['quantity' => 3])->assertAccepted();

    recalculate($body, headers: $headers)
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'idempotency_key_mismatch')
        ->assertJsonPath('errors.0.source', ['header' => 'Idempotency-Key']);
})->with([
    'different body' => [['quantity' => 4], []],
    'different pinned version' => [['quantity' => 3], ['Api-Version' => '2026-01-01']],
]);

it('scopes keys to the route and the user', function (): void {
    recalculate(['quantity' => 3])->assertAccepted();
    expect($this->postJson('baskets/8/checkout', [], ['Idempotency-Key' => 'key-1'])->json('run'))->toBe(2);

    $this->actingAs(new GenericUser(['id' => 'ada']));
    expect(recalculate(['quantity' => 3])->json('run'))->toBe(3);
});

it('keeps guests at different addresses apart', function (): void {
    $from = fn (string $ip): TestResponse => $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('baskets/7/recalculate', ['quantity' => 3], ['Idempotency-Key' => 'key-1']);

    expect($from('203.0.113.7')->json('run'))->toBe(1);

    // Someone else who sends the same key, path and body is not handed the first guest's response.
    $other = $from('198.51.100.9');
    expect($other->headers->has('Idempotent-Replayed'))->toBeFalse()
        ->and($other->json('run'))->toBe(2)
        ->and($from('203.0.113.7')->assertHeader('Idempotent-Replayed', 'true')->json('run'))->toBe(1);
});

it('scopes keys to the user when authentication is listed after the group', function (): void {
    $send = function (string $user) {
        Auth::forgetGuards(); // Guards keep their user between test requests; each real request starts fresh.

        return $this->postJson('tokened', [], ['Idempotency-Key' => 'key-1', 'Authorization' => "Bearer {$user}"]);
    };

    expect($send('ada')->json('run'))->toBe(1)
        ->and($send('grace')->json('run'))->toBe(2)
        ->and($send('ada')->assertHeader('Idempotent-Replayed', 'true')->json('run'))->toBe(1);
});

it('does not store a response for someone who signed in after the key was looked up', function (): void {
    $send = function (?string $user) {
        // Each real request starts with fresh guards and the default guard.
        Auth::forgetGuards();
        Auth::shouldUse('web');

        return $this->postJson('membered', [], ['Idempotency-Key' => 'key-1', ...($user === null ? [] : ['Authorization' => "Bearer {$user}"])]);
    };

    // The key was looked up as a guest's, so none of these is stored there for the next caller.
    expect($send('ada')->assertOk()->json())->toBe(['member' => 'ada', 'run' => 1])
        ->and($send('grace')->assertOk()->json())->toBe(['member' => 'grace', 'run' => 2])
        ->and($send('ada')->assertOk()->assertHeaderMissing('Idempotent-Replayed')->json('run'))->toBe(3);

    // A replay would answer before the middleware that turns a guest away.
    $send(null)->assertUnauthorized()->assertHeaderMissing('Idempotent-Replayed');

    // The guest's 401 is not stored either, or it would be replayed to a member who then signs in.
    expect($send('ada')->assertOk()->json('run'))->toBe(4);
});

it('stores 4xx responses', function (): void {
    recalculate([])->assertUnprocessable();
    recalculate([])->assertUnprocessable()->assertHeader('Idempotent-Replayed', 'true');
});

it('lets a 5xx, a 429 or a 401 be retried', function (int $status): void {
    $this->postJson("flaky/{$status}", [], ['Idempotency-Key' => 'key-1'])->assertStatus($status);
    $retry = $this->postJson("flaky/{$status}", [], ['Idempotency-Key' => 'key-1'])->assertOk();
    expect($retry->headers->has('Idempotent-Replayed'))->toBeFalse();
})->with([503, 429, 401]);

it('only applies to mutating requests with a key', function (): void {
    $this->getJson('baskets/7', ['Idempotency-Key' => 'key-1'])->assertOk();
    expect($this->getJson('baskets/7', ['Idempotency-Key' => 'key-1'])->assertHeaderMissing('Idempotent-Replayed')->json('run'))->toBe(2);

    config(['api.idempotency.enabled' => false]);
    recalculate(['quantity' => 3]);
    recalculate(['quantity' => 3])->assertHeaderMissing('Idempotent-Replayed');
});

it('rejects a retry while the first request is running', function (): void {
    $this->postJson('nested', [], ['Idempotency-Key' => 'key-1'])
        ->assertOk()
        ->assertJsonPath('retry.errors.0.code', 'idempotency_in_progress')
        ->assertJsonPath('retry.errors.0.status', '409');
});

it('rejects keys that are empty or too long', function (string $key): void {
    $this->postJson('baskets/8/checkout', [], ['Idempotency-Key' => $key])
        ->assertStatus(400)
        ->assertJsonPath('errors.0.code', 'invalid_idempotency_key');
})->with(['empty' => [''], 'too long' => [str_repeat('k', 256)]]);
