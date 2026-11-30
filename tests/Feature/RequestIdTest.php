<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    Route::middleware('fusion-stack')->get('ping', fn () => ['request_id' => Context::get('request_id')]);
    Route::middleware('fusion-stack')->get('fail', fn () => abort(409, 'Clash'));
});

it('generates a request ID and adds it to the header and log context', function (): void {
    $response = $this->getJson('ping')->assertOk();

    $id = $response->headers->get('X-Request-Id');

    expect($id)->toMatch('/\Areq_[0-9a-z]{26}\z/')
        ->and($response->json('request_id'))->toBe($id);
});

it('generates a different ID for each request', function (): void {
    expect($this->getJson('ping')->headers->get('X-Request-Id'))
        ->not->toBe($this->getJson('ping')->headers->get('X-Request-Id'));
});

it('keeps a valid incoming request ID', function (): void {
    $this->getJson('ping', ['X-Request-Id' => 'trace-01:abc.DEF_9'])
        ->assertHeader('X-Request-Id', 'trace-01:abc.DEF_9')
        ->assertJsonPath('request_id', 'trace-01:abc.DEF_9');
});

it('replaces an invalid incoming request ID', function (string $incoming): void {
    expect($this->getJson('ping', ['X-Request-Id' => $incoming])->headers->get('X-Request-Id'))
        ->toStartWith('req_')
        ->not->toBe($incoming);
})->with([
    'too long' => [str_repeat('a', 129)],
    'space' => ['abc def'],
    'header injection' => ["abc\r\nSet-Cookie: x=1"],
]);

it('accepts an incoming request ID at the maximum length', function (): void {
    $this->getJson('ping', ['X-Request-Id' => str_repeat('a', 128)])
        ->assertHeader('X-Request-Id', str_repeat('a', 128));
});

it('puts the same request ID in error meta and the header', function (): void {
    $response = $this->getJson('fail', ['X-Request-Id' => 'trace-42'])->assertStatus(409);

    $response->assertHeader('X-Request-Id', 'trace-42')
        ->assertJsonPath('errors.0.meta.request_id', 'trace-42');
});

it('gives errors from unmatched routes a request ID', function (): void {
    $response = $this->getJson('missing')->assertNotFound();

    expect($response->headers->get('X-Request-Id'))->toStartWith('req_')
        ->toBe($response->json('errors.0.meta.request_id'));
});

it('does nothing when disabled', function (): void {
    config(['api.request_id.enabled' => false]);

    $this->getJson('ping')->assertHeaderMissing('X-Request-Id')->assertJsonPath('request_id', null);
    $this->getJson('fail')->assertHeaderMissing('X-Request-Id')->assertJsonMissingPath('errors.0.meta');
});
