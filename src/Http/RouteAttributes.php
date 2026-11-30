<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Http;

use Illuminate\Routing\Route;
use ReflectionClass;
use ReflectionMethod;

/**
 * Reads PHP attributes from a route's controller action and controller class.
 *
 * @internal
 */
final class RouteAttributes
{
    /**
     * The action's attributes first, then the class's. Closure routes have none.
     *
     * @template T of object
     *
     * @param  class-string<T>  $attribute
     * @return list<T>
     */
    public static function of(Route $route, string $attribute): array
    {
        $controller = $route->getControllerClass();

        if ($controller === null || ! class_exists($controller)) {
            return [];
        }

        $method = $route->getActionMethod();
        $reflections = method_exists($controller, $method) ? (new ReflectionMethod($controller, $method))->getAttributes($attribute) : [];
        array_push($reflections, ...(new ReflectionClass($controller))->getAttributes($attribute));

        return array_map(fn ($reflection): object => $reflection->newInstance(), $reflections);
    }
}
