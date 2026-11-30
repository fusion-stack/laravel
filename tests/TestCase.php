<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Tests;

use FusionStack\Laravel\ApiServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [ApiServiceProvider::class];
    }
}
