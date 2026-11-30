<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Testing;

use Illuminate\Foundation\Testing\Concerns\MakesHttpRequests;

/**
 * Requests and assertions for testing a Fusion Stack API. Use it in a Laravel test case:
 *
 *     uses(InteractsWithApi::class);
 *
 *     $this->api()->version('2026-06-01')->withKey($key)->getJson('/v1/orders')
 *         ->assertJsonApiCollection('orders')
 *         ->assertDeprecated('2027-06-01');
 *
 * @mixin MakesHttpRequests
 */
trait InteractsWithApi
{
    public function api(): PendingApiRequest
    {
        return new PendingApiRequest(function (string $method, string $uri, array $data, array $headers) {
            // Guards keep the user they resolved for the rest of the test, so a request with
            // another key would act as the previous one. actingAs() without a token is kept.
            if (isset($headers['Authorization'])) {
                $this->app?->make('auth')->forgetGuards();
            }

            return $this->json($method, $uri, $data, $headers);
        });
    }

    /**
     * Snapshot the shape of a version's response: its keys and value types, as ApiShape
     * describes them. Pass $api for requests that need a key or other headers.
     *
     * @param  array<array-key, mixed>  $expected
     */
    public function assertVersionShape(string $version, string $uri, array $expected, ?PendingApiRequest $api = null): ApiTestResponse
    {
        return ($api ?? $this->api())->version($version)->getJson($uri)->assertSuccessful()->assertShape($expected);
    }
}
