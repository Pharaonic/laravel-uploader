<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Tests\Feature;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Pharaonic\Laravel\Uploader\Support\Transactions;
use Pharaonic\Laravel\Uploader\Tests\TestCase;
use RuntimeException;

class TransactionsTest extends TestCase
{
    /**
     * @var array<int, string>
     */
    private array $calls = [];

    private function transactions(): Transactions
    {
        return $this->app->make(Transactions::class);
    }

    private function register(string $name): void
    {
        $this->transactions()->afterCommit(DB::connection(), function () use ($name) {
            $this->calls[] = $name.':commit';
        });
        $this->transactions()->afterRollback(DB::connection(), function () use ($name) {
            $this->calls[] = $name.':rollback';
        });
    }

    public function test_outside_a_transaction_commit_callbacks_run_at_once(): void
    {
        $this->register('now');

        $this->assertSame(['now:commit'], $this->calls);
    }

    public function test_commit_callbacks_wait_for_the_outermost_commit(): void
    {
        DB::transaction(function () {
            $this->register('outer');

            DB::transaction(function () {
                $this->register('inner');
            });

            $this->assertSame([], $this->calls);
        });

        $this->assertSame(['outer:commit', 'inner:commit'], $this->calls);
    }

    public function test_a_rolled_back_transaction_runs_only_rollback_callbacks(): void
    {
        try {
            DB::transaction(function () {
                $this->register('outer');

                throw new RuntimeException('boom');
            });
        } catch (RuntimeException $e) {
        }

        $this->assertSame(['outer:rollback'], $this->calls);

        DB::transaction(fn () => null);
        $this->assertSame(['outer:rollback'], $this->calls);
    }

    public function test_a_rolled_back_savepoint_discards_only_its_own_callbacks(): void
    {
        DB::transaction(function () {
            $this->register('outer');

            try {
                DB::transaction(function () {
                    $this->register('inner');

                    throw new RuntimeException('boom');
                });
            } catch (RuntimeException $e) {
            }

            $this->assertSame(['inner:rollback'], $this->calls);
        });

        $this->assertSame(['inner:rollback', 'outer:commit'], $this->calls);
    }

    public function test_a_released_savepoint_follows_the_outer_transaction(): void
    {
        DB::beginTransaction();

        DB::transaction(function () {
            $this->register('released');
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
    }

    /**
     * Lower the level the way a failed commit does: no transaction event fires.
     */
    private function dropLevelSilently(bool $endOutermost): void
    {
        $connection = DB::connection();

        if ($endOutermost) {
            $connection->getPdo()->rollBack();
        }

        Closure::bind(fn () => $this->transactions = max(0, $this->transactions - 1), $connection, Connection::class)();
    }

    public function test_callbacks_of_a_transaction_ended_without_an_event_never_reach_a_later_commit(): void
    {
        DB::beginTransaction();
        $this->register('stale');
        $this->dropLevelSilently(true);
        $this->assertSame(0, DB::transactionLevel());

        DB::transaction(function () {
            $this->register('fresh');
        });

        $this->assertSame(['stale:rollback', 'fresh:commit'], $this->calls);
    }

    public function test_callbacks_of_a_savepoint_ended_without_an_event_are_discarded(): void
    {
        DB::transaction(function () {
            DB::beginTransaction();
            $this->register('stale');
            $this->dropLevelSilently(false);

            $this->register('outer');
        });

        $this->assertSame(['stale:rollback', 'outer:commit'], $this->calls);
    }

    public function test_commit_callbacks_outside_a_transaction_discard_stale_ones_first(): void
    {
        DB::beginTransaction();
        $this->register('stale');
        $this->dropLevelSilently(true);

        $this->register('now');

        $this->assertSame(['stale:rollback', 'now:commit'], $this->calls);
    }
}
