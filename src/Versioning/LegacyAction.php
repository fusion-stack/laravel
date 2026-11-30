<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Versioning;

use InvalidArgumentException;

/**
 * A frozen controller action serving a route to versions older than the one that froze it.
 *
 * @see VersionChange::$legacyControllers
 */
final readonly class LegacyAction
{
    /**
     * @param  class-string  $controller
     */
    public function __construct(
        /** The version that froze the route. The action speaks the shape from before it. */
        public ApiVersion $frozenBefore,
        public string $controller,
        public string $method,
    ) {}

    /**
     * @param  string|array{class-string, string}  $action  An invokable class, [class, method] or 'Class@method'.
     */
    public static function from(ApiVersion $frozenBefore, string|array $action): self
    {
        [$controller, $method] = is_array($action) ? $action : [...explode('@', $action, 2), '__invoke'];

        if (! class_exists($controller) || ! method_exists($controller, $method)) {
            throw new InvalidArgumentException("The legacy controller [{$controller}@{$method}] for API version {$frozenBefore} does not exist.");
        }

        return new self($frozenBefore, $controller, $method);
    }
}
