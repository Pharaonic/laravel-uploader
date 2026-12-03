<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Pharaonic\Laravel\Uploader\Support\Transactions;
use Pharaonic\Laravel\Uploader\Tests\TestCase;

function transactionService(): Transactions
{
    return app(Transactions::class);
}

function registerTransactionCallbacks(TestCase $test, string $name): void
{
    transactionService()->afterCommit(DB::connection(), function () use ($test, $name) {
        $test->calls[] = $name.':commit';
    });
    transactionService()->afterRollback(DB::connection(), function () use ($test, $name) {
        $test->calls[] = $name.':rollback';
    });
}

/**
 * Lower the level the way a failed commit does: no transaction event fires.
 */
function dropTransactionLevelSilently(bool $endOutermost): void
{
    $connection = DB::connection();

    if ($endOutermost) {
        $connection->getPdo()->rollBack();
    }

    Closure::bind(fn () => $this->transactions = max(0, $this->transactions - 1), $connection, Connection::class)();
}

beforeEach(function () {
    $this->calls = [];
});

test('outside a transaction commit callbacks run at once', function () {
    registerTransactionCallbacks($this, 'now');

    $this->assertSame(['now:commit'], $this->calls);
});

test('commit callbacks wait for the outermost commit', function () {
    DB::transaction(function () {
        registerTransactionCallbacks($this, 'outer');

        DB::transaction(function () {
            registerTransactionCallbacks($this, 'inner');
        });

        $this->assertSame([], $this->calls);
    });

    $this->assertSame(['outer:commit', 'inner:commit'], $this->calls);
});

test('a rolled back transaction runs only rollback callbacks', function () {
    try {
        DB::transaction(function () {
            registerTransactionCallbacks($this, 'outer');

            throw new RuntimeException('boom');
        });
    } catch (RuntimeException $e) {
    }

    $this->assertSame(['outer:rollback'], $this->calls);

    DB::transaction(fn () => null);
    $this->assertSame(['outer:rollback'], $this->calls);
});

test('a rolled back savepoint discards only its own callbacks', function () {
    DB::transaction(function () {
        registerTransactionCallbacks($this, 'outer');

        try {
            DB::transaction(function () {
                registerTransactionCallbacks($this, 'inner');

                throw new RuntimeException('boom');
            });
        } catch (RuntimeException $e) {
        }

        $this->assertSame(['inner:rollback'], $this->calls);
    });

    $this->assertSame(['inner:rollback', 'outer:commit'], $this->calls);
});

test('a released savepoint follows the outer transaction', function () {
    DB::beginTransaction();

    DB::transaction(function () {
        registerTransactionCallbacks($this, 'released');
    });

    // A new savepoint at the same level that rolls back must not take the released callbacks with it.
    try {
        DB::transaction(function () {
            throw new RuntimeException('boom');
        });
    } catch (RuntimeException $e) {
    }

    $this->assertSame([], $this->calls);

    DB::rollBack();

    $this->assertSame(['released:rollback'], $this->calls);
});

test('callbacks of a transaction ended without an event never reach a later commit', function () {
    DB::beginTransaction();
    registerTransactionCallbacks($this, 'stale');
    dropTransactionLevelSilently(true);
    $this->assertSame(0, DB::transactionLevel());

    DB::transaction(function () {
        registerTransactionCallbacks($this, 'fresh');
    });

    $this->assertSame(['stale:rollback', 'fresh:commit'], $this->calls);
});

test('callbacks of a savepoint ended without an event are discarded', function () {
    DB::transaction(function () {
        DB::beginTransaction();
        registerTransactionCallbacks($this, 'stale');
        dropTransactionLevelSilently(false);

        registerTransactionCallbacks($this, 'outer');
    });

    $this->assertSame(['stale:rollback', 'outer:commit'], $this->calls);
});

test('commit callbacks outside a transaction discard stale ones first', function () {
    DB::beginTransaction();
    registerTransactionCallbacks($this, 'stale');
    dropTransactionLevelSilently(true);

    registerTransactionCallbacks($this, 'now');

    $this->assertSame(['stale:rollback', 'now:commit'], $this->calls);
});
