<?php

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

        return self::ofAction($controller, $route->getActionMethod(), $attribute);
    }

    /**
     * The method's attributes first, then the class's, then those of each parent class, the
     * nearest first. PHP does not inherit class attributes, so without the parents a
     * #[RequiresScope] on a base controller would not apply to the controllers that extend it.
     *
     * @template T of object
     *
     * @param  class-string  $controller
     * @param  class-string<T>  $attribute
     * @return list<T>
     */
    public static function ofAction(string $controller, string $method, string $attribute): array
    {
        $reflections = method_exists($controller, $method) ? (new ReflectionMethod($controller, $method))->getAttributes($attribute) : [];

        for ($class = new ReflectionClass($controller); $class !== false; $class = $class->getParentClass()) {
            array_push($reflections, ...$class->getAttributes($attribute));
        }

        return array_map(fn ($reflection): object => $reflection->newInstance(), $reflections);
    }
}
