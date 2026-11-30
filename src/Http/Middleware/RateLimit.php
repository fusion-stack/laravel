<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Http\Middleware;

use Closure;
use FusionStack\Laravel\Auth\ApiClient;
use FusionStack\Laravel\Errors\ApiErrorCode;
use FusionStack\Laravel\Errors\ApiException;
use FusionStack\Laravel\Http\RateLimitExceeded;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limits requests per client, or per IP address for guests, using the limits of the client's
 * rate limit tier in `api.rate_limit.tiers`. Every response, errors included, carries
 * `RateLimit-Limit`, `RateLimit-Remaining` and `RateLimit-Reset` (seconds until the window
 * resets); a request over the limit gets a 429 `rate_limited` with `Retry-After`.
 */
final readonly class RateLimit
{
    public function __construct(
        private Repository $config,
        private RateLimiter $limiter,
        private Dispatcher $events,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->config->get('api.rate_limit.enabled')) {
            return $next($request);
        }

        $client = ApiClient::current($request);
        $tier = $this->tier($client);
        /** @var array{limit?: int|null, per_seconds?: int} $limits */
        $limits = $this->config->get("api.rate_limit.tiers.{$tier}", []);
        $limit = $limits['limit'] ?? null;

        // A tier without a limit, such as one for internal services, is unlimited.
        if ($limit === null) {
            return $next($request);
        }

        $key = 'fusion-stack:rate-limit:'.hash('sha256', $client === null ? 'ip:'.$request->ip() : 'client:'.$client->id);

        if ($this->limiter->tooManyAttempts($key, $limit)) {
            $retryAfter = max(1, $this->limiter->availableIn($key));
            $this->events->dispatch(new RateLimitExceeded($request, $client, $tier, $limit));

            throw new ApiException(
                ApiErrorCode::RateLimited,
                "This client is limited to {$limit} requests per ".($limits['per_seconds'] ?? 60)." seconds. Retry in {$retryAfter} seconds.",
                meta: ['limit' => $limit, 'retry_after' => $retryAfter],
                headers: [...$this->headers($limit, 0, $retryAfter), 'Retry-After' => (string) $retryAfter],
            );
        }

        $this->limiter->hit($key, $limits['per_seconds'] ?? 60);
        $response = $next($request);
        $response->headers->add($this->headers($limit, $this->limiter->remaining($key, $limit), $this->limiter->availableIn($key)));

        return $response;
    }

    /**
     * The client's tier, or `default` when it has none or names one that is not configured, so a
     * mistyped tier on a key never locks its owner out. Guests use `guest`, falling back to
     * `default`.
     */
    private function tier(?ApiClient $client): string
    {
        $tier = $client === null ? 'guest' : $client->rateLimitTier;

        return $tier !== null && is_array($this->config->get("api.rate_limit.tiers.{$tier}")) ? $tier : 'default';
    }

    /**
     * @return array<string, string>
     */
    private function headers(int $limit, int $remaining, int $reset): array
    {
        return [
            'RateLimit-Limit' => (string) $limit,
            'RateLimit-Remaining' => (string) max(0, $remaining),
            'RateLimit-Reset' => (string) max(0, $reset),
        ];
    }
}
