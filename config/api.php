<?php

use FusionStack\Laravel\Auth\Resolvers\ApiKeyResolver;
use FusionStack\Laravel\Auth\Resolvers\AttributeResolver;
use FusionStack\Laravel\Auth\Resolvers\SanctumResolver;

return [

    /*
    |--------------------------------------------------------------------------
    | Request IDs
    |--------------------------------------------------------------------------
    |
    | Every response carries an X-Request-Id header: a valid incoming value is
    | kept, otherwise a `req_…` ID is generated. The ID is added to the log
    | context and to the `meta` of every error object.
    |
    */

    'request_id' => [
        'enabled' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Clients
    |--------------------------------------------------------------------------
    |
    | Each request tries `guards` in order; the first that authenticates it
    | becomes the request's guard, and its resolver maps the identity to an
    | ApiClient: client ID, scopes, pinned version and rate limit tier.
    | Guards the application does not define are skipped, so `sanctum` costs
    | nothing without Laravel Sanctum. The `api_key` guard is built in: send
    | `Authorization: Bearer fs_live_…`.
    |
    | Guards without a resolver use `resolver`, which reads the attributes in
    | `attributes` from the authenticated model or token claims.
    |
    | An `fs_test_` key is for development and staging, where it is easiest
    | to leak. Production turns such keys away unless
    | `test_keys_in_production` is on.
    |
    */

    'auth' => [
        'enabled' => true,
        'guards' => ['api_key', 'sanctum'],
        'resolvers' => [
            'api_key' => ApiKeyResolver::class,
            'sanctum' => SanctumResolver::class,
        ],
        'resolver' => AttributeResolver::class,
        'attributes' => [
            'scopes' => 'api_scopes',
            'version' => 'api_version',
            'rate_limit_tier' => 'api_rate_limit_tier',
        ],
        'test_keys_in_production' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate limiting
    |--------------------------------------------------------------------------
    |
    | Requests are limited per client, or per IP address for guests, using the
    | limits of the client's tier: `rate_limit_tier` on an API key, or the
    | attribute in `auth.attributes` for other guards. Clients without a tier,
    | or with one not listed here, use `default`; guests use `guest`. A tier
    | with a null limit is unlimited. Every response carries RateLimit-Limit,
    | RateLimit-Remaining and RateLimit-Reset; requests over the limit get a
    | 429 `rate_limited` with Retry-After. Counts live in the cache store set
    | by Laravel's `cache.limiter` config.
    |
    */

    'rate_limit' => [
        'enabled' => true,
        'tiers' => [
            'guest' => ['limit' => 60, 'per_seconds' => 60],
            'default' => ['limit' => 300, 'per_seconds' => 60],
            // 'partner' => ['limit' => 3000, 'per_seconds' => 60],
            // 'internal' => ['limit' => null],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Versioning
    |--------------------------------------------------------------------------
    |
    | Date-based versioning is off by default: every request gets the current
    | API and no Api-Version header is needed. When enabled, each request is
    | pinned to the version in its Api-Version header, or to `default`.
    |
    | Versions are `YYYY-MM-DD` with an optional release name, such as
    | `2027-01-15.atlas`. The known versions are `latest`, `default`, every key
    | of `changes` (register a version with only additive changes with an
    | empty list) and every `retired` version. Unknown versions get a 400
    | `invalid_api_version` error and retired versions a 410
    | `api_version_retired` error linking to `upgrade_guide_url`.
    |
    | Released versions older than the newest `keep` are deprecated, and so
    | is every version in `deprecated`. Responses for deprecated versions
    | carry Deprecation, Sunset and a Link to `changelog_url`. After its
    | sunset a version is retired. During a brownout window it gets a 410
    | `api_version_brownout`, so clients notice before the sunset. Setting a
    | sunset on the default version retires it for clients without a pin.
    |
    | With `track_usage`, each authenticated client's version is recorded
    | once a day by a queued job; `api:version:usage` shows who uses what.
    |
    */

    'versions' => [
        'enabled' => false,

        'latest' => null,

        // The version for requests without an Api-Version header. When you turn
        // versioning on in an existing API, set this to the baseline date so
        // existing clients keep their current behaviour. Defaults to `latest`.
        'default' => null,

        'changes' => [
            // '2027-01-15.atlas' => [RenameCustomerNameToFullName::class],
        ],

        'retired' => [],

        // Null keeps every version until it is listed in `deprecated` or `retired`.
        'keep' => 2,

        'deprecated' => [
            // '2026-06-01' => [
            //     'sunset' => '2027-06-01',
            //     'brownouts' => [['start' => '2027-05-04 14:00', 'end' => '2027-05-04 15:00']],
            // ],
        ],

        'track_usage' => true,

        'upgrade_guide_url' => null,

        'changelog_url' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Queries
    |--------------------------------------------------------------------------
    |
    | Limits for collection endpoints built with ApiQuery. Requests over a
    | limit get a 400 error rather than being silently clamped.
    |
    */

    'query' => [
        'max_include_depth' => 3,
        'page_size' => 25,
        'max_page_size' => 100,
    ],

    /*
    |--------------------------------------------------------------------------
    | Idempotency
    |--------------------------------------------------------------------------
    |
    | Clients send an Idempotency-Key header to retry a request safely. The
    | first response with that key is stored and replayed to retries with
    | `Idempotent-Replayed: true`. Keys are scoped to the authenticated user,
    | the method and the path. Reusing a key for a different request (body,
    | query or pinned version) is a 422 `idempotency_key_mismatch`; a retry
    | while the first request runs is a 409 `idempotency_in_progress`. Only
    | 2xx and 4xx responses are stored, so a 5xx can be retried. A 401 and a
    | 429 are not stored either.
    |
    | `store` is a cache store that supports atomic locks; Redis is
    | recommended. Null uses the default cache store.
    |
    */

    'idempotency' => [
        'enabled' => true,
        'methods' => ['POST', 'PATCH', 'DELETE'],
        'ttl' => 60 * 60 * 24,
        // How long a request holds its key. Retries within this time get a 409.
        'lock_seconds' => 60,
        'store' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP caching
    |--------------------------------------------------------------------------
    |
    | Successful GET and HEAD responses get a weak ETag, and a request whose
    | If-None-Match matches it gets a 304 Not Modified with no body. Each API
    | version has its own ETags. Responses that set their own ETag keep it.
    |
    | They also get `cache_control`, unless a route sets its own with the
    | `cache-control:public,max-age=60` middleware or the controller with
    | #[CacheControl]. The default makes clients revalidate with the ETag
    | every time. Every GET and HEAD response gets the `vary` headers, so
    | shared caches keep versions and callers apart; Api-Version is left out
    | while versioning is off.
    |
    */

    'http_cache' => [
        'etags' => true,
        'cache_control' => 'private, no-cache',
        'vary' => ['Api-Version', 'Authorization', 'Accept'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Response cache
    |--------------------------------------------------------------------------
    |
    | Successful GET responses of actions marked #[CacheResponse] are kept in
    | `store` (null for the default cache store) in the latest version's
    | shape, so one entry serves every pinned version. Nothing is cached
    | until an action opts in; `enabled` switches every one off at once.
    | Models using FlushesResponseCache flush their tags when saved or
    | deleted. Tags work on every cache store.
    |
    */

    'response_cache' => [
        'enabled' => true,
        'store' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | OpenAPI
    |--------------------------------------------------------------------------
    |
    | `php artisan api:openapi --api-version=2026-06-01` writes an OpenAPI 3.1
    | document of the routes in the `fusion-stack` middleware group, as that
    | version sees them. Null `title` uses app.name and null `servers` uses
    | app.url. `version` is used only while versioning is off. List your own
    | error code enums in `error_codes` to document them with the package's.
    | Describe actions with #[Endpoint], or hide them with hidden: true.
    |
    */

    'openapi' => [
        'title' => null,
        'description' => null,
        'servers' => null,
        'version' => '1.0.0',
        'error_codes' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | API reference
    |--------------------------------------------------------------------------
    |
    | An API reference at `path`, rendered by Scalar, or Redoc with
    | `renderer` => 'redoc', with a switcher between the released versions
    | that are not retired, the latest first, and a changelog page. The route
    | is public; for a private API, add middleware such as ['web', 'auth'].
    | `scalar.config` is passed to Scalar.createApiReference, for options
    | such as 'theme'. Without a 'theme' or 'customCss', the reference uses
    | Fusion Stack's colours. Scalar's developer toolbar and AI assistant are
    | off unless set here.
    |
    | Each renderer's script is loaded from `url`, a fixed version on a CDN.
    | The browser only runs it when it matches `integrity`, so a file that
    | changed on the CDN never runs on your reference. When you change a
    | `url`, such as to a newer version or a copy you host, set `integrity`
    | to that file's hash, or to null to load it unchecked.
    |
    */

    'docs' => [
        'enabled' => true,
        'path' => 'docs',
        'middleware' => [],
        'renderer' => 'scalar',
        'scalar' => [
            'url' => 'https://cdn.jsdelivr.net/npm/@scalar/api-reference@1.86.1/dist/browser/standalone.js',
            'integrity' => 'sha384-v1p/+OBXCeOjkLrNN8uhg7ZOlv9i0cnHZzvLyo2n6tk/P+xsqdL3Lqj89PT3V1Ly',
            'config' => [],
        ],
        'redoc' => [
            'url' => 'https://cdn.redoc.ly/redoc/v2.5.4/bundles/redoc.standalone.js',
            'integrity' => 'sha384-w447zOpYfw/1Tv/5AK9NfHTlQIqE3RVR6KY62jCyy9zNDgO64cMwGGP1Fj0zJVf5',
        ],
        // api:docs:lint lists what has no description. 'fail' also exits with an error, for CI.
        'lint' => 'warn',
    ],

    /*
    |--------------------------------------------------------------------------
    | Webhooks
    |--------------------------------------------------------------------------
    |
    | WebhookEvent::dispatch() records a delivery for each active endpoint
    | that subscribes to the event and queues it on `connection` and `queue`
    | (null for the defaults). Each delivery is sent in the endpoint's pinned
    | version, signed with `Webhook-Signature: t=<timestamp>,v1=<hmac>`, and
    | waits `timeout` seconds for a response.
    |
    | A failed delivery is retried after each delay in `backoff` (seconds),
    | then marked failed. The defaults make 8 attempts over about 23 hours.
    | The sync queue cannot delay jobs, so there each delivery is tried once.
    | After `disable_after` deliveries in a row fail, the endpoint is disabled
    | and WebhookEndpointDisabled is dispatched (null never disables).
    |
    | Endpoint URLs often come from users, so a delivery is only sent to an
    | address on the public internet, and redirects are not followed. Turn on
    | `allow_private_addresses` to deliver to localhost and private networks,
    | such as in development or to your own internal services.
    |
    */

    'webhooks' => [
        'connection' => null,
        'queue' => null,
        'timeout' => 10,
        'backoff' => [60, 300, 1800, 3600, 10800, 21600, 43200],
        'disable_after' => 5,
        'allow_private_addresses' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Errors
    |--------------------------------------------------------------------------
    |
    | Exceptions on requests matching these paths are rendered as JSON:API
    | error documents. Narrow this to your API's prefix, such as 'v1/*', when
    | the application also serves web pages.
    |
    */

    'errors' => [
        'paths' => ['*'],
    ],

];
