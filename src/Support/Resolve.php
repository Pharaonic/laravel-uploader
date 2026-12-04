<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Support;

use Illuminate\Container\Container;
use RuntimeException;

/**
 * Resolves a service from the container with its type checked.
 *
 * @internal
 */
final class Resolve
{
    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     *
     * @throws RuntimeException if the container returns something else.
     */
    public static function make(string $class): object
    {
        $instance = Container::getInstance()->make($class);

        if (! $instance instanceof $class) {
            throw new RuntimeException(Messages::get('container', ['class' => $class]));
        }

        return $instance;
    }
}
