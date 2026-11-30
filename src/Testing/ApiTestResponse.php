<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Testing;

use DateTimeImmutable;
use DateTimeZone;
use FusionStack\Laravel\Errors\ErrorCode;
use FusionStack\Laravel\Errors\ExceptionRenderer;
use FusionStack\Laravel\Http\Middleware\Idempotency;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert as PHPUnit;
use Symfony\Component\HttpFoundation\Response;

/**
 * A test response with assertions for Fusion Stack APIs. PendingApiRequest returns it.
 *
 * @extends TestResponse<Response>
 */
class ApiTestResponse extends TestResponse
{
    /**
     * A successful JSON:API document whose `data` is one resource, of $type and $id when given.
     */
    public function assertJsonApiResource(?string $type = null, int|string|null $id = null): static
    {
        $data = $this->jsonApiData();
        PHPUnit::assertFalse(array_is_list($data) && $data !== [], 'Expected `data` to be one resource, not a list.');
        $this->assertResourceObject($data, $type);

        if ($id !== null) {
            PHPUnit::assertSame((string) $id, $data['id'], 'The resource has a different id.');
        }

        return $this;
    }

    /**
     * A successful JSON:API document whose `data` is a list of resources, each of $type and
     * $count of them when given.
     */
    public function assertJsonApiCollection(?string $type = null, ?int $count = null): static
    {
        $data = $this->jsonApiData();
        PHPUnit::assertTrue(array_is_list($data), 'Expected `data` to be a list of resources.');

        foreach ($data as $resource) {
            PHPUnit::assertIsArray($resource, 'Each item of `data` must be a resource object.');
            $this->assertResourceObject($resource, $type);
        }

        if ($count !== null) {
            PHPUnit::assertCount($count, $data, "Expected {$count} resources in `data`.");
        }

        return $this;
    }

    /**
     * A JSON:API error document with an error of $code. The status must be $status, or the
     * code's own status when $code is an ErrorCode and no status is given.
     */
    public function assertApiError(ErrorCode|string $code, ?int $status = null): static
    {
        $value = $code instanceof ErrorCode ? (string) $code->value : $code;
        $status ??= $code instanceof ErrorCode ? $code->status() : null;

        PHPUnit::assertStringStartsWith(ExceptionRenderer::CONTENT_TYPE, (string) $this->headers->get('Content-Type'), 'Expected a JSON:API error document.');
        $errors = $this->json('errors');
        PHPUnit::assertIsArray($errors, 'Expected an `errors` list.');
        $codes = array_map(fn (mixed $error): mixed => is_array($error) ? ($error['code'] ?? null) : null, $errors);

        PHPUnit::assertContains($value, $codes, "Expected an error [{$value}]; got [".implode(', ', array_map(strval(...), array_filter($codes, is_scalar(...)))).'].');

        if ($status !== null) {
            $this->assertStatus($status);
        }

        return $this;
    }

    /** The response was replayed from an earlier request with the same Idempotency-Key. */
    public function assertIdempotentReplay(): static
    {
        PHPUnit::assertSame('true', $this->headers->get(Idempotency::REPLAYED_HEADER), 'Expected a replayed response (Idempotent-Replayed: true).');

        return $this;
    }

    /** The response ran the request: it was not replayed. */
    public function assertNotIdempotentReplay(): static
    {
        PHPUnit::assertFalse($this->headers->has(Idempotency::REPLAYED_HEADER), 'Expected the request to run, not be replayed.');

        return $this;
    }

    /**
     * The version the response was served in is deprecated, sunsetting on $sunset (Y-m-d) when given.
     */
    public function assertDeprecated(?string $sunset = null): static
    {
        PHPUnit::assertTrue($this->headers->has('Deprecation'), 'Expected a Deprecation header.');

        if ($sunset !== null) {
            $header = $this->headers->get('Sunset');
            PHPUnit::assertNotNull($header, 'Expected a Sunset header.');
            $date = DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $header, new DateTimeZone('UTC'));
            PHPUnit::assertSame($sunset, $date === false ? $header : $date->format('Y-m-d'), 'The Sunset header has a different date.');
        }

        return $this;
    }

    public function assertNotDeprecated(): static
    {
        PHPUnit::assertFalse($this->headers->has('Deprecation'), 'Expected no Deprecation header.');

        return $this;
    }

    /**
     * The body's shape: its keys, with each value replaced by its JSON type and each list by
     * the shape of its first item. Key order does not matter.
     *
     *     ['data' => ['type' => 'string', 'id' => 'string', 'attributes' => ['name' => 'string', 'total' => 'integer']]]
     *
     * @param  array<array-key, mixed>  $expected
     */
    public function assertShape(array $expected): static
    {
        PHPUnit::assertEquals($expected, ApiShape::of($this->json()), 'The response has a different shape.');

        return $this;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function jsonApiData(): array
    {
        $this->assertSuccessful();
        PHPUnit::assertStringStartsWith(ExceptionRenderer::CONTENT_TYPE, (string) $this->headers->get('Content-Type'), 'Expected a JSON:API document.');
        $data = $this->json('data');
        PHPUnit::assertIsArray($data, 'Expected a `data` member.');

        return $data;
    }

    /**
     * @param  array<array-key, mixed>  $resource
     */
    private function assertResourceObject(array $resource, ?string $type): void
    {
        PHPUnit::assertIsString($resource['type'] ?? null, 'A resource object needs a string `type`.');
        PHPUnit::assertIsString($resource['id'] ?? null, 'A resource object needs a string `id`.');

        if ($type !== null) {
            PHPUnit::assertSame($type, $resource['type'], 'The resource has a different type.');
        }
    }
}
