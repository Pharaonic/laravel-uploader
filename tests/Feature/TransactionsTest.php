<?php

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
