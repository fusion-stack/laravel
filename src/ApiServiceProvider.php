<?php

declare(strict_types=1);

namespace FusionStack\Laravel;

use Illuminate\Support\ServiceProvider;

final class ApiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/api.php', 'api');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/api.php' => $this->app->configPath('api.php'),
            ], 'fusion-stack-config');
        }
    }
}
