<?php

declare(strict_types=1);

use FusionStack\Laravel\Tests\Fixtures\RenameFullNameToDisplayName;
use FusionStack\Laravel\Tests\Fixtures\RenameNameToFullName;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/fusion-stack-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->root.'/config');
    $this->app->useConfigPath($this->root.'/config');
    // Generated classes go in Testbench's app directory, whose namespace Laravel can detect.
    $this->versionsPath = app_path('Api/Versions');
    $this->configFile = $this->root.'/config/api.php';

    file_put_contents($this->configFile, <<<'PHP'
        <?php

        return [
            'versions' => [
                'enabled' => true,
                'latest' => '2026-06-01',
                'default' => null,
                'changes' => [
                    // '2027-01-15.atlas' => [Example::class],
                    '2026-06-01' => [
                        \FusionStack\Laravel\Tests\Fixtures\RenameNameToFullName::class,
                    ],
                    '2027-01-15.atlas' => [],
                ],
                'retired' => [],
            ],
        ];
        PHP);
});

afterEach(function (): void {
    File::deleteDirectory($this->root);
    File::deleteDirectory(app_path('Api'));
});

function versionsConfig(string $path): array
{
    return (require $path)['versions'];
}

function uniqueClass(string $prefix): string
{
    return $prefix.bin2hex(random_bytes(4));
}

it('scaffolds a change class and registers it under a new version', function (): void {
    $class = uniqueClass('RenameEmail');

    $this->artisan('api:version:make', ['name' => $class, '--date' => '2027-03-01'])
        ->expectsOutputToContain('Registered for 2027-03-01, an unreleased version')
        ->assertSuccessful();

    $source = (string) file_get_contents($this->versionsPath."/{$class}.php");

    expect($source)->toContain('namespace App\Api\Versions;', "final class {$class} extends VersionChange")
        ->and(versionsConfig($this->configFile)['changes'])->toMatchArray([
            '2027-03-01' => ["App\\Api\\Versions\\{$class}"],
            '2027-01-15.atlas' => [],
        ]);
});

it('appends to an existing version matched by date', function (string $date, string $key, array $before): void {
    $class = uniqueClass('Change');

    $this->artisan('api:version:make', ['name' => $class, '--date' => $date])->assertSuccessful();

    expect(versionsConfig($this->configFile)['changes'][$key])->toBe([...$before, "App\\Api\\Versions\\{$class}"]);
})->with([
    'multi-line list' => ['2026-06-01', '2026-06-01', [RenameNameToFullName::class]],
    'empty list of a named version' => ['2027-01-15', '2027-01-15.atlas', []],
]);

it('warns when adding a change to a released version', function (): void {
    $this->artisan('api:version:make', ['name' => uniqueClass('Late'), '--date' => '2026-06-01'])
        ->expectsOutputToContain('breaking for their clients')
        ->assertSuccessful();
});

it('defaults the version to today', function (): void {
    Date::setTestNow('2027-05-04 10:00:00');
    $class = uniqueClass('Today');

    $this->artisan('api:version:make', ['name' => $class])->assertSuccessful();

    expect(versionsConfig($this->configFile)['changes']['2027-05-04'])->toBe(["App\\Api\\Versions\\{$class}"]);
});

it('creates nothing when the change cannot be registered', function (Closure $setup, string $error): void {
    $setup($this);
    $before = file_exists($this->configFile) ? file_get_contents($this->configFile) : null;
    $class = uniqueClass('Broken');

    $this->artisan('api:version:make', ['name' => $class, '--date' => '2027-03-01'])
        ->expectsOutputToContain($error)
        ->assertFailed();

    expect(file_exists($this->versionsPath."/{$class}.php"))->toBeFalse()
        ->and(file_exists($this->configFile) ? file_get_contents($this->configFile) : null)->toBe($before);
})->with([
    'config not published' => [fn ($test) => unlink($test->configFile), 'vendor:publish --tag=fusion-stack-config'],
    'config would be invalid' => [fn ($test) => file_put_contents($test->configFile, str_replace("'latest' => '2026-06-01'", "'latest' => null", file_get_contents($test->configFile))), 'Set api.versions.latest'],
]);

it('rejects an invalid date', function (): void {
    $this->artisan('api:version:make', ['name' => 'Whatever', '--date' => '2027-13-01'])->assertFailed();

    expect(File::exists(app_path('Api')))->toBeFalse();
});

it('releases a version, keeping its release name and pinning the default', function (): void {
    $this->artisan('api:version:release', ['version' => '2027-01-15'])
        ->expectsOutputToContain('Set the default version to 2026-06-01')
        ->expectsOutputToContain('Released 2027-01-15.atlas')
        ->assertSuccessful();

    expect(versionsConfig($this->configFile))->toMatchArray(['latest' => '2027-01-15.atlas', 'default' => '2026-06-01']);
});

it('leaves an explicit default alone', function (): void {
    file_put_contents($this->configFile, str_replace("'default' => null", "'default' => '2026-06-01'", file_get_contents($this->configFile)));

    $this->artisan('api:version:release', ['version' => '2027-02-01'])->assertSuccessful();

    expect(versionsConfig($this->configFile))->toMatchArray(['latest' => '2027-02-01', 'default' => '2026-06-01']);
});

it('refuses to release a version that is not newer', function (string $version): void {
    $before = file_get_contents($this->configFile);

    $this->artisan('api:version:release', ['version' => $version])
        ->expectsOutputToContain('is not newer than the latest version')
        ->assertFailed();

    expect(file_get_contents($this->configFile))->toBe($before);
})->with(['2026-06-01', '2026-01-01']);

it('refuses a release name that clashes with the registered one', function (): void {
    $this->artisan('api:version:release', ['version' => '2027-01-15.borealis'])
        ->expectsOutputToContain('share a date')
        ->assertFailed();
});

it('works on the published config file', function (): void {
    copy(dirname(__DIR__, 2).'/config/api.php', $this->configFile);
    $class = uniqueClass('First');

    $this->artisan('api:version:release', ['version' => '2026-11-30'])->assertSuccessful();
    $this->artisan('api:version:make', ['name' => $class, '--date' => '2027-01-15.atlas'])->assertSuccessful();

    expect(versionsConfig($this->configFile))->toMatchArray([
        'latest' => '2026-11-30',
        'default' => null,
        'changes' => ['2027-01-15.atlas' => ["App\\Api\\Versions\\{$class}"]],
    ])->and(file_get_contents($this->configFile))->toContain(
        "// '2027-01-15.atlas' => [RenameCustomerNameToFullName::class],",
        // Imported, in order, as Pint's Laravel preset wants, rather than fully qualified.
        "use App\\Api\\Versions\\{$class};\nuse FusionStack\\Laravel\\Auth\\Resolvers\\ApiKeyResolver;",
        "'2027-01-15.atlas' => [{$class}::class],",
    );
});

it('lists versions with their status and changes', function (): void {
    config(['api.versions' => [
        'enabled' => true,
        'latest' => '2026-11-30',
        'default' => '2026-06-01',
        'changes' => [
            '2026-06-01' => [RenameNameToFullName::class],
            '2027-01-15.atlas' => [RenameFullNameToDisplayName::class],
        ],
        'retired' => ['2026-01-01'],
    ]]);

    $this->artisan('api:version:list')
        ->expectsTable(['Version', 'Status', 'Changes', 'Description'], [
            ['2027-01-15.atlas', 'unreleased', 1, '• customer.full_name renamed to customer.display_name'],
            ['2026-11-30', 'latest', 0, ''],
            ['2026-06-01', 'default', 1, '• customer.name renamed to customer.full_name'],
            ['2026-01-01', 'retired', 0, ''],
        ])
        ->assertSuccessful();
});

it('refuses to overwrite an existing class', function (): void {
    $class = uniqueClass('Twice');

    $this->artisan('api:version:make', ['name' => $class, '--date' => '2027-03-01'])->assertSuccessful();
    $this->artisan('api:version:make', ['name' => $class, '--date' => '2027-04-01'])
        ->expectsOutputToContain('already exists')
        ->assertFailed();

    expect(versionsConfig($this->configFile)['changes'])->not->toHaveKey('2027-04-01');
});
