<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Console;

use FusionStack\Laravel\Versioning\ApiVersion;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'api:version:make')]
final class MakeVersionChangeCommand extends Command
{
    protected $signature = 'api:version:make
        {name : The change class, such as RenameCustomerNameToFullName}
        {--date= : The version that introduces the change, such as 2027-01-15 or 2027-01-15.atlas. Defaults to today}';

    protected $description = 'Create a version change class in app/Api/Versions and register it in config/api.php';

    public function handle(Filesystem $files): int
    {
        $name = Str::studly($this->argument('name'));
        $date = $this->option('date');
        $version = ApiVersion::parse(is_string($date) ? $date : Date::now()->format('Y-m-d'));

        if (preg_match('/\A[A-Z][A-Za-z0-9]*\z/', $name) !== 1) {
            $this->components->error('The name must be a class name, such as RenameCustomerNameToFullName.');

            return self::FAILURE;
        }

        if ($version === null) {
            $this->components->error('The --date option must be a version such as 2027-01-15 or 2027-01-15.atlas.');

            return self::FAILURE;
        }

        $namespace = $this->laravel->getNamespace().'Api\\Versions';
        $class = "{$namespace}\\{$name}";
        $path = $this->laravel->path("Api/Versions/{$name}.php");

        if ($files->exists($path)) {
            $this->components->error("{$path} already exists.");

            return self::FAILURE;
        }

        try {
            $config = new ConfigFile($this->laravel->configPath('api.php'));

            $files->ensureDirectoryExists(dirname($path));
            $files->put($path, str_replace(
                ['{{ namespace }}', '{{ class }}'],
                [$namespace, $name],
                $files->get(__DIR__.'/stubs/version-change.stub'),
            ));

            require_once $path;

            /** @var class-string $class */
            $config->addChange((string) $version, $class);
            $registry = $config->save();
        } catch (RuntimeException $e) {
            $files->delete($path);
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Created {$path}.");

        $registered = $registry->findByDate($version->date) ?? $version;

        if ($registry->isUnreleased($registered)) {
            $this->components->info("Registered for {$registered}, an unreleased version. Release it with: php artisan api:version:release {$registered}");
        } else {
            $this->components->info("Registered for {$registered}, a released version.");
            $this->components->warn('Changes to released versions are breaking for their clients. Use a new version date unless this version is not live yet.');
        }

        return self::SUCCESS;
    }
}
