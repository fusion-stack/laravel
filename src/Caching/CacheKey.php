<?php

namespace FusionStack\Laravel\Caching;

use FusionStack\Laravel\Auth\ApiClient;
use FusionStack\Laravel\Versioning\ApiVersion;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Stringable;

/**
 * A cache key for what a request asks for: method, path, pinned version, account and query
 * parameters. Query parameters are normalised, so `include=a,b` and `include=b,a` share a key
 * while `sort=a,b` and `sort=b,a` do not. The account defaults to the caller, so data scoped
 * to one caller is never served to another; widen it only for data the wider group may see.
 *
 *     Cache::remember((string) CacheKey::for($request)->account("team:{$teamId}"), 60, fn () => ...);
 */
final readonly class CacheKey implements Stringable
{
    /** Query parameters whose comma-separated values are sets, so order does not matter. */
    private const array UNORDERED = ['include', 'fields'];

    private function __construct(
        private Request $request,
        private ?string $account,
        private bool $versioned,
    ) {}

    /**
     * The key for the request, scoped to its client. A user signed in through a guard that is
     * not in `api.auth.guards` has no client, so the key is scoped to the user instead; only a
     * request nobody is signed in to is a `guest`.
     */
    public static function for(Request $request): self
    {
        return new self($request, ApiClient::current($request)->id ?? self::user($request) ?? 'guest', true);
    }

    /**
     * Scope the key to an account or tenant instead of the client, such as `team:5`, or null to
     * share it with every caller.
     */
    public function account(?string $account): self
    {
        return new self($this->request, $account, $this->versioned);
    }

    /**
     * Leave the pinned version out, for values in the latest version's shape that serve every
     * version, such as responses cached before the down-transform.
     */
    public function withoutVersion(): self
    {
        return new self($this->request, $this->account, false);
    }

    /**
     * What the key is made of, for debugging.
     *
     * @return array{method: string, path: string, version: string|null, account: string|null, query: array<array-key, mixed>}
     */
    public function parts(): array
    {
        $version = $this->request->attributes->get(ApiVersion::class);

        return [
            'method' => $this->request->isMethod('HEAD') ? 'GET' : $this->request->method(),
            'path' => '/'.ltrim($this->request->path(), '/'),
            'version' => $this->versioned && $version instanceof ApiVersion ? (string) $version : null,
            'account' => $this->account,
            'query' => self::normalise($this->request->query->all()),
        ];
    }

    public function __toString(): string
    {
        // A query string may hold bytes that are not UTF-8, which json_encode refuses by default.
        // They are substituted, and anything else it refuses throws: a key made from a failed
        // encoding would be the same for every caller, path and query.
        return 'fusion-stack:'.hash('xxh128', json_encode($this->parts(), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }

    private static function user(Request $request): ?string
    {
        $user = $request->user();

        if (! $user instanceof Authenticatable) {
            return null;
        }

        $id = $user->getAuthIdentifier();

        return $user::class.':'.(is_scalar($id) ? (string) $id : json_encode($id, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<array-key, mixed>  $query
     * @return array<array-key, mixed>
     */
    private static function normalise(array $query, ?string $parent = null): array
    {
        ksort($query);

        foreach ($query as $key => $value) {
            if (is_array($value)) {
                $query[$key] = self::normalise($value, $parent ?? (string) $key);
            } elseif (is_string($value) && in_array($parent ?? (string) $key, self::UNORDERED, true)) {
                $values = explode(',', $value);
                sort($values);
                $query[$key] = implode(',', $values);
            }
        }

        return $query;
    }
}
