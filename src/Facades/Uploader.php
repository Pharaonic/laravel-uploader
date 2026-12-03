<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static array<mixed> options() Get uploader options.
 * @method static \Pharaonic\Laravel\Uploader\Classes\Router route() Create a new Router instance.
 * @method static \Pharaonic\Laravel\Uploader\Models\Upload upload(\Illuminate\Http\UploadedFile|string $file, array<mixed> $options = []) Upload a new file.
 * @method static mixed withoutEvents(callable $callback) Run the callback without dispatching the package's events.
 *
 * @see \Pharaonic\Laravel\Uploader\Classes\Uploader
 */
class Uploader extends Facade
{
    protected static function getFacadeAccessor()
    {
        return 'pharaonic.uploader';
    }
}
