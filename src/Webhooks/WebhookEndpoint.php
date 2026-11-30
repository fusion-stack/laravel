<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Webhooks;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A URL that receives webhooks for the event types it subscribes to, in the version it is
 * pinned to, signed with its secret.
 *
 * @property int $id
 * @property string $url
 * @property string|null $description
 * @property string $secret
 * @property list<string> $events
 * @property string|null $version
 * @property bool $active
 * @property int $consecutive_failures
 * @property Carbon|null $disabled_at
 * @property string|null $owner_type
 * @property int|string|null $owner_id
 *
 * @phpstan-consistent-constructor
 */
class WebhookEndpoint extends Model
{
    public const string SECRET_PREFIX = 'whsec_';

    protected $table = 'webhook_endpoints';

    protected $guarded = ['id'];

    protected $hidden = ['secret'];

    /**
     * Create an endpoint with a new secret. It is pinned to $version, or to the latest version
     * when versioning is on, so later breaking changes never reach it until it is upgraded.
     *
     * @param  list<string>  $events  Event types, with patterns such as `order.*`.
     * @param  array<string, mixed>  $attributes  Other columns, such as `description` or the owner.
     */
    public static function register(string $url, array $events = ['*'], ?string $version = null, array $attributes = []): static
    {
        $config = app('config');

        if ($version === null && $config->get('api.versions.enabled')) {
            $latest = $config->get('api.versions.latest');
            $version = is_string($latest) ? $latest : null;
        }

        $endpoint = new static([...$attributes, 'url' => $url, 'events' => $events, 'version' => $version, 'active' => true]);
        $endpoint->secret = self::SECRET_PREFIX.Str::random(32);
        $endpoint->save();

        return $endpoint;
    }

    public function subscribesTo(string $type): bool
    {
        return Str::is($this->events, $type);
    }

    /** Replace the secret, such as after a leak. Receivers must switch to the new one. */
    public function rotateSecret(): string
    {
        $this->forceFill(['secret' => self::SECRET_PREFIX.Str::random(32)])->save();

        return $this->secret;
    }

    /** Turn the endpoint back on, such as after it was disabled for failing, with a clean slate. */
    public function enable(): void
    {
        $this->forceFill(['active' => true, 'consecutive_failures' => 0, 'disabled_at' => null])->save();
    }

    /**
     * @return HasMany<WebhookDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    /**
     * Who the endpoint belongs to, such as a team. Events with an owner reach only its endpoints.
     *
     * @return MorphTo<Model, $this>
     */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'events' => 'array', 'active' => 'boolean', 'consecutive_failures' => 'integer', 'disabled_at' => 'datetime'];
    }
}
