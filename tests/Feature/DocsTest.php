<?php

use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/*
 * 2025-01-01        retired: hidden
 * 2026-01-01        deprecated, sunset 2099-01-01
 * 2026-02-01        deprecated without a sunset
 * 2026-06-01.atlas  latest
 * 2027-01-01        unreleased: hidden
 */
beforeEach(function (): void {
    config([
        'app.name' => 'Shop API',
        'api.versions' => [
            'enabled' => true,
            'latest' => '2026-06-01.atlas',
            'default' => '2026-01-01',
            'changes' => ['2026-01-01' => [], '2026-02-01' => [], '2026-06-01.atlas' => [], '2027-01-01' => []],
            'retired' => ['2025-01-01'],
            'deprecated' => ['2026-01-01' => ['sunset' => '2099-01-01'], '2026-02-01' => []],
        ],
    ]);

    Route::middleware('fusion-stack')->get('orders', fn () => [])->name('orders.index');
});

/** Register the docs routes again, as the service provider would with the current config. */
function reloadDocsRoutes(): void
{
    app('router')->setRoutes(new RouteCollection);
    require dirname(__DIR__, 2).'/routes/docs.php';
    app('router')->getRoutes()->refreshNameLookups();
}

function scalarConfiguration(TestResponse $response): array
{
    preg_match("/Scalar\\.createApiReference\\('#app', (.+)\\)<\\/script>/", (string) $response->getContent(), $match);

    return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
}

it('offers the released versions that are not retired, the latest first and by default', function (): void {
    config(['api.docs.scalar.config' => ['theme' => 'moon']]);

    $response = $this->get('/docs')->assertOk()->assertHeader('Content-Type', 'text/html; charset=utf-8');

    expect(scalarConfiguration($response))->toBe([
        'showDeveloperTools' => 'never',
        'agent' => ['disabled' => true],
        'theme' => 'moon',
        'sources' => [
            ['title' => '2026-06-01.atlas (latest)', 'slug' => '2026-06-01-atlas', 'url' => url('/docs/openapi.json?version=2026-06-01.atlas'), 'default' => true],
            ['title' => '2026-02-01 (deprecated)', 'slug' => '2026-02-01', 'url' => url('/docs/openapi.json?version=2026-02-01'), 'default' => false],
            ['title' => '2026-01-01 (sunset 2099-01-01)', 'slug' => '2026-01-01', 'url' => url('/docs/openapi.json?version=2026-01-01'), 'default' => false],
        ],
        'metaData' => ['title' => 'Shop API'],
    ])
        ->and($response->getContent())->toContain('<script src="https://cdn.jsdelivr.net/npm/@scalar/api-reference@1.86.1/dist/browser/standalone.js" integrity="sha384-v1p/+OBXCeOjkLrNN8uhg7ZOlv9i0cnHZzvLyo2n6tk/P+xsqdL3Lqj89PT3V1Ly" crossorigin="anonymous"></script>');
});

it('loads another script unchecked, or checked against its own hash', function (string $renderer): void {
    // The default hash would make the browser refuse any other file, so it must not be kept.
    config(['api.docs.renderer' => $renderer, "api.docs.{$renderer}" => ['url' => '/vendor/reference.js?a=1&b=2']]);
    expect($this->get('/docs')->assertOk()->getContent())->toContain('<script src="/vendor/reference.js?a=1&amp;b=2"></script>')
        ->not->toContain('integrity=');

    config(["api.docs.{$renderer}.integrity" => 'sha384-"own']);
    expect($this->get('/docs')->assertOk()->getContent())
        ->toContain('<script src="/vendor/reference.js?a=1&amp;b=2" integrity="sha384-&quot;own" crossorigin="anonymous"></script>');
})->with(['scalar', 'redoc']);

it('themes the reference and hides Scalar\'s own tools, unless the application sets them', function (): void {
    $default = scalarConfiguration($this->get('/docs')->assertOk());

    expect($default)->toMatchArray(['showDeveloperTools' => 'never', 'agent' => ['disabled' => true], 'theme' => 'none'])
        ->and($default['customCss'])->toContain('--scalar-color-accent');

    config(['api.docs.scalar.config' => ['customCss' => 'body { color: red }', 'showDeveloperTools' => 'always']]);
    $own = scalarConfiguration($this->get('/docs')->assertOk());

    expect($own)->toMatchArray(['showDeveloperTools' => 'always', 'customCss' => 'body { color: red }'])
        ->and($own)->not->toHaveKey('theme');
});

it('serves the OpenAPI document of each offered version, linking the changelog', function (): void {
    config(['api.openapi.description' => 'Orders and customers.']);

    expect($this->getJson('/docs/openapi.json')->assertOk()->json('info'))->toMatchArray([
        'version' => '2026-06-01.atlas',
        'description' => "Orders and customers.\n\n[Changelog](".url('/docs/changelog').'): what changed in each version.',
    ])
        ->and($this->getJson('/docs/openapi.json?version=2026-01-01')->assertOk()->json('info.version'))->toBe('2026-01-01')
        // A date finds the release on that date.
        ->and($this->getJson('/docs/openapi.json?version=2026-06-01')->assertOk()->json('info.version'))->toBe('2026-06-01.atlas')
        ->and($this->getJson('/docs/openapi.json')->json('paths'))->toHaveKey('/orders')->not->toHaveKey('/docs');

    foreach (['2025-01-01', '2027-01-01', '2026-03-01', 'soon'] as $hidden) {
        $this->getJson("/docs/openapi.json?version={$hidden}")->assertNotFound();
    }
});

it('renders the changelog of the released versions', function (): void {
    $html = (string) $this->get('/docs/changelog')->assertOk()->getContent();

    expect($html)->toContain('<title>Changelog · Shop API</title>', '<a href="'.url('/docs').'">← API reference</a>', '<h2>2026-06-01.atlas</h2>', '<h2>2025-01-01</h2>')
        ->not->toContain('2027-01-01');
});

it('renders with Redoc and a version select', function (): void {
    config(['api.docs.renderer' => 'redoc']);

    $latest = (string) $this->get('/docs')->assertOk()->getContent();
    $old = (string) $this->get('/docs?version=2026-01-01')->assertOk()->getContent();

    expect($latest)->toContain(
        '<option value="2026-06-01-atlas" selected>2026-06-01.atlas (latest)</option><option value="2026-02-01">2026-02-01 (deprecated)</option><option value="2026-01-01">2026-01-01 (sunset 2099-01-01)</option></select>',
        'Redoc.init("'.url('/docs/openapi.json?version=2026-06-01.atlas').'"',
        '<script src="https://cdn.redoc.ly/redoc/v2.5.4/bundles/redoc.standalone.js" integrity="sha384-w447zOpYfw/1Tv/5AK9NfHTlQIqE3RVR6KY62jCyy9zNDgO64cMwGGP1Fj0zJVf5" crossorigin="anonymous"></script>',
        '<a href="'.url('/docs/changelog').'">Changelog</a>',
    )
        ->and($old)->toContain('<option value="2026-01-01" selected>', 'Redoc.init("'.url('/docs/openapi.json?version=2026-01-01').'"')
        ->not->toContain('<option value="2026-06-01-atlas" selected>');
});

it('escapes the title in the page and in the script', function (string $renderer): void {
    config(['app.name' => '</script><script>alert(1)</script>', 'api.docs.renderer' => $renderer]);

    expect($this->get('/docs')->assertOk()->getContent())->not->toContain('<script>alert(1)')
        ->toContain('&lt;/script&gt;&lt;script&gt;alert(1)&lt;/script&gt;');
})->with(['scalar', 'redoc']);

it('documents the unversioned API while versioning is off', function (): void {
    config(['api.versions.enabled' => false]);

    expect(scalarConfiguration($this->get('/docs'))['sources'])->toBe([
        ['title' => 'Shop API', 'slug' => 'api', 'url' => url('/docs/openapi.json'), 'default' => true],
    ])
        ->and($this->getJson('/docs/openapi.json')->assertOk()->json('info.description'))->toBeNull();

    $this->get('/docs/changelog')->assertNotFound();
});

it('serves the docs at the configured path behind the configured middleware', function (): void {
    config(['api.docs.path' => 'reference', 'api.docs.middleware' => ['auth']]);
    reloadDocsRoutes();

    $this->getJson('/reference')->assertUnauthorized();
    $this->getJson('/reference/openapi.json')->assertUnauthorized();
    $this->getJson('/docs')->assertNotFound();
});

it('serves no docs when disabled', function (): void {
    config(['api.docs.enabled' => false]);
    reloadDocsRoutes();

    $this->get('/docs')->assertNotFound();
    $this->get('/docs/openapi.json')->assertNotFound();
});
