<?php

declare(strict_types=1);

it('merges the package config with versioning off by default', function (): void {
    expect(config('api.versions.enabled'))->toBeFalse();
});
