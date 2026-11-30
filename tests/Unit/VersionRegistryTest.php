<?php

declare(strict_types=1);

use FusionStack\Laravel\Versioning\ApiVersion;
use FusionStack\Laravel\Versioning\VersionRegistry;

it('parses versions', function (string $value, string $date, ?string $name): void {
    $version = ApiVersion::parse($value);

    expect($version?->date)->toBe($date)
        ->and($version?->name)->toBe($name)
        ->and((string) $version)->toBe($value);
})->with([
    ['2026-11-30', '2026-11-30', null],
    ['2027-01-15.atlas', '2027-01-15', 'atlas'],
    ['2028-02-29.big-bang2', '2028-02-29', 'big-bang2'],
]);

it('rejects malformed versions', function (string $value): void {
    expect(ApiVersion::parse($value))->toBeNull();
})->with(['2026-1-30', '2027-02-29', '2026-11-30.', '2026-11-30.2nd', '2026-11-30.atlas.x', '2026-11-30T00:00', '']);

it('rejects invalid version config', function (array $config, string $message): void {
    expect(fn () => VersionRegistry::fromConfig($config))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'no latest' => [['latest' => null], 'Set api.versions.latest'],
    'malformed version' => [['latest' => '2026-11-30', 'changes' => ['2026-6-1' => []]], '[2026-6-1] is not a valid API version'],
    'two names on one date' => [['latest' => '2027-01-15.atlas', 'changes' => ['2027-01-15.borealis' => []]], 'share a date'],
    'default after latest' => [['latest' => '2026-11-30', 'default' => '2027-01-15'], 'newer than the latest version'],
    'retired after latest' => [['latest' => '2026-11-30', 'retired' => ['2027-01-15']], 'newer than the latest version'],
    'retired default' => [['latest' => '2026-11-30', 'default' => '2026-06-01', 'retired' => ['2026-06-01']], 'cannot be retired'],
    'retired latest' => [['latest' => '2026-11-30', 'retired' => ['2026-11-30']], 'cannot be retired'],
    'deprecated latest' => [['latest' => '2026-11-30', 'deprecated' => ['2026-11-30' => []]], 'cannot be deprecated'],
    'deprecated unknown version' => [['latest' => '2026-11-30', 'deprecated' => ['2026-06-01' => []]], 'is not a version of this API'],
    'deprecated with another name' => [['latest' => '2026-11-30', 'changes' => ['2026-06-01.atlas' => []], 'deprecated' => ['2026-06-01.borealis' => []]], 'is not a version of this API'],
    'bad sunset' => [['latest' => '2026-11-30', 'changes' => ['2026-06-01' => []], 'deprecated' => ['2026-06-01' => ['sunset' => 'soon-ish']]], 'deprecated.2026-06-01.sunset needs dates'],
    'brownout ends before it starts' => [['latest' => '2026-11-30', 'changes' => ['2026-06-01' => []], 'deprecated' => ['2026-06-01' => ['brownouts' => [['start' => '2027-01-02', 'end' => '2027-01-01']]]]], 'ends before it starts'],
    'keep zero' => [['latest' => '2026-11-30', 'keep' => 0], 'at least 1'],
]);
