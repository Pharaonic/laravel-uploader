<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Tests;

/**
 * Runs each test inside the transaction RefreshDatabase opens around a test on
 * a conventional database: without Laravel's transaction events, never committed.
 */
abstract class RefreshDatabaseTestCase extends TestCase
{
    public function refreshDatabase()
    {
        parent::refreshDatabase();

        $this->beginDatabaseTransaction();
    }
}
