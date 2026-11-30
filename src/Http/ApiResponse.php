<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use stdClass;

/**
 * Plain JSON responses for action endpoints, such as `POST /v1/baskets/{id}/recalculate`.
 * Resource endpoints return JsonApiResource instead. Version transforms apply to both.
 */
final class ApiResponse
{
    /**
     * 200 with a JSON body. An empty body is `{}`.
     *
     * @param  array<array-key, mixed>|\JsonSerializable  $data
     * @param  array<string, string>  $headers
     */
    public static function ok(array|\JsonSerializable $data = [], array $headers = []): JsonResponse
    {
        return self::json(200, $data, $headers);
    }

    /**
     * 202 for work that was queued. $location is where the client can check on it.
     *
     * @param  array<array-key, mixed>|\JsonSerializable  $data
     * @param  array<string, string>  $headers
     */
    public static function accepted(array|\JsonSerializable $data = [], ?string $location = null, array $headers = []): JsonResponse
    {
        return self::json(202, $data, $location === null ? $headers : [...$headers, 'Location' => $location]);
    }

    /**
     * 204 with no body.
     *
     * @param  array<string, string>  $headers
     */
    public static function noContent(array $headers = []): Response
    {
        return new Response('', 204, $headers);
    }

    /**
     * @param  array<array-key, mixed>|\JsonSerializable  $data
     * @param  array<string, string>  $headers
     */
    private static function json(int $status, array|\JsonSerializable $data, array $headers): JsonResponse
    {
        return new JsonResponse($data === [] ? new stdClass : $data, $status, $headers);
    }
}
