<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Testing;

use Closure;
use FusionStack\Laravel\Http\Middleware\Idempotency;
use FusionStack\Laravel\Versioning\VersionResolver;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A request to the API from a test, built up with the headers clients send. Each method returns
 * a copy, so a configured request can be reused:
 *
 *     $api = $this->api()->version('2026-06-01')->withKey($key);
 *     $api->getJson('/v1/orders')->assertJsonApiCollection('orders');
 *     $api->postJson('/v1/orders', $body)->assertJsonApiResource('orders');
 */
final readonly class PendingApiRequest
{
    /**
     * @param  Closure(string, string, array<array-key, mixed>, array<string, string>): TestResponse<Response>  $send  The test case's json().
     * @param  array<string, string>  $headers
     */
    public function __construct(
        private Closure $send,
        private array $headers = [],
    ) {}

    /** Send the Api-Version header. */
    public function version(string $version): self
    {
        return $this->withHeaders([VersionResolver::HEADER => $version]);
    }

    /** Authenticate with an API key's plain-text value, such as the second value from ApiKey::issue(). */
    public function withKey(string $key): self
    {
        return $this->withToken($key);
    }

    /** Authenticate with a bearer token from any configured guard. */
    public function withToken(string $token): self
    {
        return $this->withHeaders(['Authorization' => "Bearer {$token}"]);
    }

    public function withIdempotencyKey(string $key): self
    {
        return $this->withHeaders([Idempotency::HEADER => $key]);
    }

    /**
     * @param  array<string, string>  $headers
     */
    public function withHeaders(array $headers): self
    {
        return new self($this->send, [...$this->headers, ...$headers]);
    }

    public function getJson(string $uri): ApiTestResponse
    {
        return $this->json('GET', $uri);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public function postJson(string $uri, array $data = []): ApiTestResponse
    {
        return $this->json('POST', $uri, $data);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public function putJson(string $uri, array $data = []): ApiTestResponse
    {
        return $this->json('PUT', $uri, $data);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public function patchJson(string $uri, array $data = []): ApiTestResponse
    {
        return $this->json('PATCH', $uri, $data);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public function deleteJson(string $uri, array $data = []): ApiTestResponse
    {
        return $this->json('DELETE', $uri, $data);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public function json(string $method, string $uri, array $data = []): ApiTestResponse
    {
        $response = ($this->send)($method, $uri, $data, $this->headers);

        return new ApiTestResponse($response->baseResponse, $response->baseRequest);
    }
}
