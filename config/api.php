<?php

declare(strict_types=1);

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

        'upgrade_guide_url' => null,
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
    | 2xx and 4xx responses are stored, so a 5xx can be retried.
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
