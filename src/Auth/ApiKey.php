<?php

namespace FusionStack\Laravel\Auth;

use DateTimeInterface;
use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A server-to-server API key, authenticated by the `api_key` guard with
 * `Authorization: Bearer fs_live_…`. Only a hash of the key is stored; issue() returns the key
 * itself once. A key works until it is revoked or reaches `expires_at`. An `fs_test_` key is for
 * development and staging: production turns it away unless `api.auth.test_keys_in_production`
 * is on, so a test key that leaks from a laptop or a CI log opens nothing there.
 *
 * @property int $id
 * @property string $name
 * @property string $prefix
 * @property string $hint
 * @property string $token_hash
 * @property list<string>|null $scopes
 * @property string|null $version
 * @property string|null $rate_limit_tier
 * @property Carbon|null $last_used_at
 * @property Carbon|null $revoked_at
 * @property Carbon|null $expires_at
 *
 * @phpstan-consistent-constructor
 */
class ApiKey extends Model implements AuthenticatableContract
{
    use Authenticatable;

    public const string LIVE_PREFIX = 'fs_live_';

    public const string TEST_PREFIX = 'fs_test_';

    protected $table = 'api_keys';

    protected $guarded = ['id', 'token_hash'];

    protected $hidden = ['token_hash'];

    /**
     * Create a key. It is pinned to $version, or to the latest version when versioning is on,
     * so later breaking changes never reach it until it is upgraded.
     *
     * @param  list<string>  $scopes
     * @param  array<string, mixed>  $attributes  Other columns, such as `rate_limit_tier` or the owner.
     * @param  DateTimeInterface|null  $expiresAt  When the key stops working. Null never expires.
     * @return array{static, string} The key and its plain-text value, which is not stored.
     */
    public static function issue(string $name, array $scopes = [], ?string $version = null, bool $test = false, array $attributes = [], ?DateTimeInterface $expiresAt = null): array
    {
        $prefix = $test ? self::TEST_PREFIX : self::LIVE_PREFIX;
        $plain = $prefix.Str::random(40);
        $config = app('config');

        if ($version === null && $config->get('api.versions.enabled')) {
            $latest = $config->get('api.versions.latest');
            $version = is_string($latest) ? $latest : null;
        }

        $key = new static([...$attributes, 'name' => $name, 'prefix' => $prefix, 'hint' => substr($plain, -4), 'scopes' => $scopes, 'version' => $version]);

        if ($expiresAt !== null) {
            $key->expires_at = Carbon::instance($expiresAt);
        }

        $key->token_hash = hash('sha256', $plain);
        $key->save();

        return [$key, $plain];
    }

    /**
     * The key with this plain-text value, unless it is revoked or expired, or a test key in
     * production. Values without a key prefix are not looked up, so other bearer tokens, such as
     * Sanctum's, cost no query.
     */
    public static function findByToken(string $token): ?static
    {
        $test = str_starts_with($token, self::TEST_PREFIX);

        if (! $test && ! str_starts_with($token, self::LIVE_PREFIX)) {
            return null;
        }

        if ($test && app()->isProduction() && ! app('config')->get('api.auth.test_keys_in_production')) {
            return null;
        }

        $key = static::query()->where('token_hash', hash('sha256', $token))->whereNull('revoked_at')->first();

        // Checked here, not in the query, so keys keep working in an application that has not
        // yet run the migration that adds the column.
        return $key?->expires_at?->lte(now()) === true ? null : $key;
    }

    /**
     * Record a use, at most once a minute so busy keys do not write on every request.
     */
    public function touchLastUsed(): static
    {
        if ($this->last_used_at === null || $this->last_used_at->lt(now()->subMinute())) {
            $this->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return $this;
    }

    public function revoke(): void
    {
        $this->forceFill(['revoked_at' => now()])->save();
    }

    /**
     * Pin the key to a version, such as when its owner upgrades. Null follows the default.
     */
    public function pinTo(?string $version): void
    {
        $this->forceFill(['version' => $version])->save();
    }

    /**
     * Who the key belongs to, such as a team or a user. Optional.
     *
     * @return MorphTo<Model, $this>
     */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    protected function casts(): array
    {
        return ['scopes' => 'array', 'last_used_at' => 'datetime', 'revoked_at' => 'datetime', 'expires_at' => 'datetime'];
    }
}
