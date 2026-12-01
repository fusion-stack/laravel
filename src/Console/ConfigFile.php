<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Console;

use FusionStack\Laravel\Versioning\VersionRegistry;
use RuntimeException;
use Throwable;

/**
 * Edits the `versions` section of a published config/api.php as text, so comments and layout
 * survive. Every edit is checked by loading the edited file and building a VersionRegistry from
 * it; an edit that would leave the config invalid is not saved.
 *
 * @internal
 */
final class ConfigFile
{
    private string $contents;

    public function __construct(private readonly string $path)
    {
        if (! is_file($path)) {
            throw new RuntimeException("{$path} does not exist. Publish it with: php artisan vendor:publish --tag=fusion-stack-config");
        }

        $this->contents = (string) file_get_contents($path);
    }

    /**
     * The current value of a top-level key in the versions section, when it is a string or null.
     */
    public function get(string $key): ?string
    {
        $value = $this->match($key)[2];

        return $value === 'null' ? null : trim($value, "'\"");
    }

    /**
     * Set a top-level key in the versions section to a string literal.
     */
    public function set(string $key, string $value): void
    {
        [$offset, $length] = $this->match($key);

        $this->contents = substr_replace($this->contents, var_export($value, true), $offset, $length);
    }

    /**
     * Append a change class to a version's list in `changes`, adding the version when it is
     * missing. The version is matched by date, so `2027-01-15` finds `2027-01-15.atlas`.
     *
     * @param  class-string  $class
     */
    public function addChange(string $version, string $class): void
    {
        // First, as it moves everything after the imports.
        $reference = $this->import($class);
        [$start, $end] = $this->arrayBounds('/[\'"]changes[\'"]\s*=>\s*\[/', 0);
        $date = substr($version, 0, 10);
        $block = substr($this->contents, $start, $end - $start);

        // Entries start a line, which skips commented-out examples.
        if (preg_match('/^[ \t]*[\'"]'.preg_quote($date, '/').'(\.[a-z0-9-]+)?[\'"]\s*=>\s*\[/m', $block, $match, PREG_OFFSET_CAPTURE) === 1) {
            [, $listEnd] = $this->arrayBounds('/\G.*?\[/s', $start + $match[0][1]);
            $before = rtrim(substr($this->contents, 0, $listEnd));
            $insert = match (true) {
                str_ends_with($before, '[') => $reference,
                str_ends_with($before, ',') => ' '.$reference,
                default => ', '.$reference,
            };

            $this->contents = substr_replace($this->contents, $insert, strlen($before), 0);

            return;
        }

        $indent = preg_match('/\n([ \t]*)[\'"]changes[\'"]/', $this->contents, $indentMatch) === 1 ? $indentMatch[1] : '        ';
        $line = "\n{$indent}    ".var_export($version, true)." => [{$reference}],";

        $this->contents = substr_replace($this->contents, $line, $start, 0);
    }

    /**
     * Import a class at the top of the file, as Pint's Laravel preset wants, and return how to
     * refer to it. It stays fully qualified when another class is imported under its name.
     */
    private function import(string $class): string
    {
        $class = ltrim($class, '\\');
        $short = substr((string) strrchr('\\'.$class, '\\'), 1);

        if (preg_match('/^use\s+'.preg_quote($class, '/').'\s*;/m', $this->contents) === 1) {
            return $short.'::class';
        }

        if (preg_match('/^use\s+[^;]*(\\\\|\s+as\s+|\s)'.preg_quote($short, '/').'\s*;/mi', $this->contents) === 1) {
            return '\\'.$class.'::class';
        }

        preg_match_all('/^use\s+([^;(]+);\n/m', $this->contents, $uses, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        if ($uses === []) {
            // After declare(strict_types=1), or after <?php when there is none.
            if (preg_match('/^(declare\s*\(strict_types\s*=\s*1\)\s*;|<\?php)[ \t]*\n/m', $this->contents, $match, PREG_OFFSET_CAPTURE) !== 1) {
                return '\\'.$class.'::class';
            }

            $this->contents = substr_replace($this->contents, "\nuse {$class};\n", $match[0][1] + strlen($match[0][0]), 0);

            return $short.'::class';
        }

        // In alphabetical order, before the first import that sorts after it.
        $offset = null;

        foreach ($uses as $use) {
            if (strcasecmp(trim($use[1][0]), $class) > 0) {
                $offset = $use[0][1];

                break;
            }
        }

        $last = $uses[count($uses) - 1][0];
        $this->contents = substr_replace($this->contents, "use {$class};\n", $offset ?? $last[1] + strlen($last[0]), 0);

        return $short.'::class';
    }

    /**
     * Check the edited config builds a valid registry, then write it.
     */
    public function save(): VersionRegistry
    {
        $registry = $this->registry();

        file_put_contents($this->path, $this->contents);

        return $registry;
    }

    /**
     * The registry the edited config builds.
     *
     * @throws RuntimeException When the config is invalid.
     */
    public function registry(): VersionRegistry
    {
        $temporary = tempnam(sys_get_temp_dir(), 'fusion-stack-config');

        try {
            file_put_contents($temporary, $this->contents);
            $config = require $temporary;
            $versions = is_array($config) && is_array($config['versions'] ?? null) ? $config['versions'] : [];
            /** @var array<string, mixed> $versions */
            $registry = VersionRegistry::fromConfig($versions);
        } catch (Throwable $e) {
            throw new RuntimeException("The change would leave {$this->path} invalid, so it was not saved: {$e->getMessage()}", 0, $e);
        } finally {
            @unlink($temporary);
        }

        return $registry;
    }

    /**
     * Find `'key' => value,` in the versions section.
     *
     * @return array{int, int, string} Offset and length of the value, and the value.
     */
    private function match(string $key): array
    {
        [$start, $end] = $this->arrayBounds('/[\'"]versions[\'"]\s*=>\s*\[/', 0);
        $section = substr($this->contents, $start, $end - $start);

        if (preg_match('/\n\s*[\'"]'.preg_quote($key, '/').'[\'"]\s*=>\s*([^,\n]*),/', $section, $match, PREG_OFFSET_CAPTURE) !== 1) {
            throw new RuntimeException("Could not find api.versions.{$key} in {$this->path}.");
        }

        $value = trim($match[1][0]);

        if ($value !== 'null' && preg_match('/\A([\'"])[^\'"]*\1\z/', $value) !== 1) {
            throw new RuntimeException("api.versions.{$key} in {$this->path} is set to {$value}. Set it to a version string by hand.");
        }

        return [$start + $match[1][1], strlen($match[1][0]), $value];
    }

    /**
     * The offsets just inside the brackets of the array opened by the first match of a pattern.
     *
     * @return array{int, int}
     */
    private function arrayBounds(string $pattern, int $from): array
    {
        if (preg_match($pattern, $this->contents, $match, PREG_OFFSET_CAPTURE, $from) !== 1) {
            throw new RuntimeException("Could not find the api.versions config in {$this->path}.");
        }

        $start = $match[0][1] + strlen($match[0][0]);
        $depth = 1;

        for ($i = $start, $length = strlen($this->contents); $i < $length; $i++) {
            $depth += match ($this->contents[$i]) {
                '[' => 1,
                ']' => -1,
                default => 0,
            };

            if ($depth === 0) {
                return [$start, $i];
            }
        }

        throw new RuntimeException("Unbalanced brackets in {$this->path}.");
    }
}
