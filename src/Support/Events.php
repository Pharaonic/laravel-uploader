<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Support;

use Illuminate\Support\Facades\Config;

/**
 * Decides whether the package dispatches its events: the `events` config switch
 * and the `withoutEvents()` scopes.
 *
 * The decision is taken when the work is done, and the caller keeps it until the
 * event is dispatched after the commit, so a scope that ended before the commit
 * still suppresses it.
 *
 * @internal
 */
final class Events
{
    /**
     * Depth of the active withoutEvents() scopes.
     */
    private int $suppressed = 0;

    /**
     * Determine whether events of work done now are dispatched.
     */
    public function enabled(): bool
    {
        return $this->suppressed === 0 && (bool) Config::get('pharaonic.uploader.events', true);
    }

    /**
     * Run the callback with the package's events suppressed.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function withoutEvents(callable $callback): mixed
    {
        $this->suppressed++;

        try {
            return $callback();
        } finally {
            $this->suppressed--;
        }
    }
}
