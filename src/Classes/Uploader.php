<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Classes;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use Pharaonic\Laravel\Uploader\Actions\CreateFile;
use Pharaonic\Laravel\Uploader\Models\Upload;
use Pharaonic\Laravel\Uploader\Support\Events;
use Pharaonic\Laravel\Uploader\Support\Messages;
use Pharaonic\Laravel\Uploader\Support\Resolve;

class Uploader
{
    /**
     * The options list, as last read from the configuration.
     *
     * @var array<mixed>
     */
    protected array $options;

    /**
     * Create a new Uploader instance.
     */
    public function __construct()
    {
        $this->options();
    }

    /**
     * Get uploader options.
     *
     * They are read from `pharaonic.uploader` on every call, so a configuration
     * changed during a request or a worker's lifetime is always the one used.
     *
     * @return array<mixed>
     */
    public function options()
    {
        $options = Config::get('pharaonic.uploader');

        return $this->options = is_array($options) ? $options : [];
    }

    /**
     * Create a new Router instance.
     *
     * @return Router
     */
    public function route()
    {
        return new Router($this->options());
    }

    /**
     * Upload a new file.
     *
     * @param  array<mixed>  $options
     * @return Upload
     *
     * @throws InvalidArgumentException if the file path does not exist.
     */
    public function upload(UploadedFile|string $file, array $options = [])
    {
        if (is_string($file)) {
            if (! is_file($file)) {
                throw new InvalidArgumentException(Messages::get('path_missing'));
            }

            $file = new UploadedFile($file, basename($file));
        }

        return (new CreateFile)->handle($file, $options);
    }

    /**
     * Run the callback without dispatching the package's events for the work it does.
     *
     * Scopes nest, and the previous state is restored even when the callback throws.
     * Events of work done inside the scope stay suppressed when its transaction
     * commits later, and so do those of media processing it queued. Laravel's own
     * events and other packages' events are not affected.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function withoutEvents(callable $callback)
    {
        return Resolve::make(Events::class)->withoutEvents($callback);
    }
}
