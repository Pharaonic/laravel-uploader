<?php

namespace Pharaonic\Laravel\Uploader\Tests\Feature;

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
}
