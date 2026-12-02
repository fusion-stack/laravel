<?php

use FusionStack\Laravel\Auth\ApiClient;
use FusionStack\Laravel\Caching\CacheKey;
use FusionStack\Laravel\Versioning\ApiVersion;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;

function keyFor(string $uri, ?string $client = 'api_key:1', ?string $version = '2026-06-01', string $method = 'GET'): CacheKey
{
    $request = Request::create($uri, $method);

    if ($client !== null) {
        $request->attributes->set(ApiClient::class, new ApiClient($client));
    }

    if ($version !== null) {
        $request->attributes->set(ApiVersion::class, ApiVersion::fromString($version));
    }

    return CacheKey::for($request);
}

it('describes the request', function (): void {
    expect(keyFor('/v1/orders?sort=-total&page[size]=2&include=customer')->parts())->toBe([
        'method' => 'GET',
        'path' => '/v1/orders',
        'version' => '2026-06-01',
        'account' => 'api_key:1',
        'query' => ['include' => 'customer', 'page' => ['size' => '2'], 'sort' => '-total'],
    ]);
});

it('shares a key between requests for the same thing', function (string $a, string $b): void {
    expect((string) keyFor($a))->toBe((string) keyFor($b));
})->with([
    'parameter order' => ['/v1/orders?sort=total&page[size]=2', '/v1/orders?page[size]=2&sort=total'],
    'include order' => ['/v1/orders?include=customer,lines', '/v1/orders?include=lines,customer'],
    'fieldset order' => ['/v1/orders?fields[orders]=total,status', '/v1/orders?fields[orders]=status,total'],
    'filter order' => ['/v1/orders?filter[a]=1&filter[b]=2', '/v1/orders?filter[b]=2&filter[a]=1'],
]);

it('separates requests for different things', function (CacheKey $other): void {
    expect((string) $other)->not->toBe((string) keyFor('/v1/orders?sort=total,status'));
})->with([
    'sort order matters' => fn () => keyFor('/v1/orders?sort=status,total'),
    'path' => fn () => keyFor('/v1/customers?sort=total,status'),
    'method' => fn () => keyFor('/v1/orders?sort=total,status', method: 'POST'),
    'version' => fn () => keyFor('/v1/orders?sort=total,status', version: '2026-01-01'),
    'client' => fn () => keyFor('/v1/orders?sort=total,status', client: 'api_key:2'),
    'guest' => fn () => keyFor('/v1/orders?sort=total,status', client: null),
    'extra parameter' => fn () => keyFor('/v1/orders?sort=total,status&page[after]=x'),
]);

it('widens the account and drops the version on request', function (): void {
    $ada = keyFor('/v1/orders', client: 'api_key:1');
    $grace = keyFor('/v1/orders', client: 'api_key:2');

    expect((string) $ada->account('team:5'))->toBe((string) $grace->account('team:5'))
        ->and((string) $ada->account('team:5'))->not->toBe((string) $ada->account('team:6'))
        ->and((string) $ada->account(null))->toBe((string) $grace->account(null))
        ->and((string) $ada->withoutVersion())->toBe((string) keyFor('/v1/orders', version: '2026-01-01')->withoutVersion())
        ->and((string) $ada)->not->toBe((string) $ada->withoutVersion())
        ->and((string) keyFor('/v1/orders', method: 'HEAD'))->toBe((string) $ada);
});

it('keeps callers and paths apart when the query is not valid UTF-8', function (): void {
    $key = (string) keyFor('/v1/orders?filter[name]=%FF');

    expect($key)->not->toBe((string) keyFor('/v1/orders?filter[name]=%FF', client: 'api_key:2'))
        ->and($key)->not->toBe((string) keyFor('/v1/orders?filter[name]=%FF', client: null))
        ->and($key)->not->toBe((string) keyFor('/v1/customers?filter[name]=%FF'))
        ->and($key)->not->toBe((string) keyFor('/v1/orders?filter[name]=a'));
});

it('scopes the key to the signed-in user when the request has no client', function (): void {
    $account = function (?string $user): ?string {
        $request = Request::create('/v1/orders');
        $request->setUserResolver(fn () => $user === null ? null : new GenericUser(['id' => $user]));

        return CacheKey::for($request)->parts()['account'];
    };

    expect($account('ada'))->toBe(GenericUser::class.':ada')
        ->and($account('grace'))->toBe(GenericUser::class.':grace')
        ->and($account(null))->toBe('guest');
});
