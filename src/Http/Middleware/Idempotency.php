<?php

namespace FusionStack\Laravel\Http\Middleware;

use Closure;
use FusionStack\Laravel\Auth\ApiClient;
use FusionStack\Laravel\Errors\ApiErrorCode;
use FusionStack\Laravel\Errors\ApiException;
use FusionStack\Laravel\Idempotency\IdempotencyStore;
use FusionStack\Laravel\Idempotency\IdempotentReplay;
use FusionStack\Laravel\Idempotency\StoredResponse;
use FusionStack\Laravel\Versioning\ApiVersion;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes retries of POST, PATCH and DELETE requests safe. The first request with an
 * `Idempotency-Key` runs under a lock and its response is stored; retries get that response
 * back with `Idempotent-Replayed: true` instead of running again. Runs before the version
 * transforms, so it stores and replays the response exactly as the pinned version sees it.
 *
 * Keys belong to whoever the request is from when it reaches this middleware. A response is not
 * stored when that changed by the time it was made, so authenticate before this middleware, as
 * Laravel's `auth` middleware does wherever it is listed, for retries to be replayed.
 */
final readonly class Idempotency
{
    public const string HEADER = 'Idempotency-Key';

    public const string REPLAYED_HEADER = 'Idempotent-Replayed';

    /** Headers that belong to one delivery of the response, not to the response itself. */
    private const array UNSTORED_HEADERS = ['date', 'x-request-id'];

    public function __construct(
        private Repository $config,
        private IdempotencyStore $store,
        private Dispatcher $events,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->headers->get(self::HEADER);
        /** @var list<string> $methods */
        $methods = $this->config->get('api.idempotency.methods', ['POST', 'PATCH', 'DELETE']);

        if ($key === null || ! $this->config->get('api.idempotency.enabled') || ! in_array($request->method(), $methods, true)) {
            return $next($request);
        }

        if ($key === '' || strlen($key) > 255) {
            throw new ApiException(ApiErrorCode::InvalidIdempotencyKey, 'Use a unique value of up to 255 characters, such as a UUID.', header: self::HEADER);
        }

        $scope = $this->scope($request);
        $storeKey = hash('sha256', implode("\n", [$scope, $request->method(), $request->path(), $key]));
        $fingerprint = $this->fingerprint($request);

        if (($stored = $this->store->get($storeKey)) !== null) {
            return $this->replay($request, $key, $stored, $fingerprint);
        }

        /** @var int $lockSeconds */
        $lockSeconds = $this->config->get('api.idempotency.lock_seconds', 60);
        $lock = $this->store->lock($storeKey, $lockSeconds)
            ?? throw new ApiException(ApiErrorCode::IdempotencyInProgress, 'A request with this Idempotency-Key is still running. Retry when it has finished.', header: self::HEADER);

        try {
            // The first request may have finished between the lookup and the lock.
            if (($stored = $this->store->get($storeKey)) !== null) {
                return $this->replay($request, $key, $stored, $fingerprint);
            }

            $response = $next($request);

            // Middleware after this one may have signed someone in, such as an application's own
            // authentication middleware, which Laravel does not sort before this one. The key was
            // looked up for whoever the request belonged to before that, so storing the response
            // there would replay it to them: for a guest's scope, to any guest at that address.
            if ($this->scope($request) === $scope) {
                $this->remember($storeKey, $fingerprint, $response);
            }

            return $response;
        } finally {
            $lock->release();
        }
    }

    /**
     * Who the key belongs to, so clients cannot replay each other's responses. A guest has only
     * an address to go by, as for rate limits, so guests at one address share their keys.
     */
    private function scope(Request $request): string
    {
        $client = ApiClient::current($request);

        if ($client !== null) {
            return 'client:'.$client->idempotencyScope;
        }

        $user = $request->user();

        if (! $user instanceof Authenticatable) {
            return 'guest:'.$request->ip();
        }

        $id = $user->getAuthIdentifier();

        return $user::class.':'.(is_scalar($id) ? (string) $id : json_encode($id));
    }

    /**
     * What the request asked for. A retry must match it; the pinned version counts, since the
     * stored response is in that version's shape.
     */
    private function fingerprint(Request $request): string
    {
        $version = $request->attributes->get(ApiVersion::class);

        return hash('sha256', implode("\n", [
            $version instanceof ApiVersion ? (string) $version : '',
            (string) $request->getQueryString(),
            $request->getContent(),
        ]));
    }

    private function replay(Request $request, string $key, StoredResponse $stored, string $fingerprint): Response
    {
        if (! hash_equals($stored->fingerprint, $fingerprint)) {
            throw new ApiException(ApiErrorCode::IdempotencyKeyMismatch, 'This Idempotency-Key was used for a different request. Use a new key for each new request.', header: self::HEADER);
        }

        $this->events->dispatch(new IdempotentReplay($request, $key, $stored->status));

        $response = new HttpResponse($stored->body, $stored->status, $stored->headers);
        $response->headers->set(self::REPLAYED_HEADER, 'true');

        return $response;
    }

    /**
     * Store 2xx and 4xx responses. A 5xx, a 429 or a 401 says nothing final about the request, so
     * it is not stored and the client can retry it: a 401 is about the caller's credentials, and
     * a stored one would be replayed to them after they signed in.
     */
    private function remember(string $storeKey, string $fingerprint, Response $response): void
    {
        $status = $response->getStatusCode();
        $body = $response->getContent();

        $storable = ($status >= 200 && $status < 300) || ($status >= 400 && $status < 500 && ! in_array($status, [401, 429], true));

        if (! $storable || $body === false) {
            return;
        }

        /** @var array<string, list<string|null>> $headers */
        $headers = array_filter($response->headers->allPreserveCaseWithoutCookies(), fn (string $name): bool => ! in_array(strtolower($name), self::UNSTORED_HEADERS, true), ARRAY_FILTER_USE_KEY);

        /** @var int $ttl */
        $ttl = $this->config->get('api.idempotency.ttl', 86400);
        $this->store->put($storeKey, new StoredResponse($fingerprint, $status, $headers, $body), $ttl);
    }
}
