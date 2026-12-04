<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;

/**
 * Runs callbacks once the outermost database transaction commits or rolls back.
 *
 * Laravel's own after-commit support exists only from 8.19, so the package keeps
 * its own on every line through the connection's transaction events. Outside a
 * transaction, commit callbacks run at once and rollback callbacks never run.
 *
 * Laravel lowers the transaction level without an event when a commit fails, so
 * callbacks registered above the level a transaction begins, commits or rolls
 * back at are treated as rolled back first: they never reach a later commit.
 *
 * Levels opened without a transaction event, as the transaction a test's
 * RefreshDatabase opens and never commits, do not count: the outermost
 * transaction is the first one opened above them, as with Laravel's own
 * after-commit handling, and callbacks registered at those levels run at once.
 *
 * @internal
 */
class Transactions
{
    /**
     * Pending callbacks per connection name.
     *
     * @var array<string, array<int, array{level: int, commit: Closure|null, rollback: Closure|null}>>
     */
    private array $pending = [];

    /**
     * The levels opened without a transaction event, per connection name.
     *
     * @var array<string, int>
     */
    private array $base = [];

    /**
     * The level each connection was at after its last transaction event.
     *
     * @var array<string, int>
     */
    private array $seen = [];

    /**
     * Run the callback after the connection's outermost transaction commits.
     */
    public function afterCommit(ConnectionInterface $connection, Closure $callback): void
    {
        $name = self::name($connection);
        $level = $connection->transactionLevel();

        if (! $this->tracks($name, $level)) {
            $this->discardAbove($name, $level);
            $callback();

            return;
        }

        $this->push($connection, $callback, null);
    }

    /**
     * Run the callback if the connection's current transaction rolls back.
     */
    public function afterRollback(ConnectionInterface $connection, Closure $callback): void
    {
        if ($this->tracks(self::name($connection), $connection->transactionLevel())) {
            $this->push($connection, null, $callback);
        }
    }

    /**
     * Handle a transaction beginning (any level): earlier ones at that level or above have ended.
     */
    public function began(TransactionBeginning $event): void
    {
        $name = (string) $event->connectionName;
        $level = $event->connection->transactionLevel();
        $below = $level - 1;

        if ($below > ($this->seen[$name] ?? 0)) {
            // The levels opened since the last event began without one.
            $this->base[$name] = $below;
        } else {
            $this->lower($name, $below);
        }

        $this->seen[$name] = $level;
        $this->discardAbove($name, $below);
    }

    /**
     * Handle a committed transaction (any level).
     */
    public function committed(TransactionCommitted $event): void
    {
        $name = (string) $event->connectionName;
        $level = $event->connection->transactionLevel();
        $base = $this->ended($name, $level);

        // The transaction that committed was at $level + 1; anything above it ended unnoticed.
        $this->discardAbove($name, $level + 1);

        if (! isset($this->pending[$name])) {
            return;
        }

        if ($level > $base) {
            // A savepoint was released: its callbacks now belong to the enclosing level.
            foreach ($this->pending[$name] as $index => $entry) {
                $this->pending[$name][$index]['level'] = min($entry['level'], $level);
            }

            return;
        }

        $entries = $this->pending[$name];
        unset($this->pending[$name]);

        foreach ($entries as $entry) {
            if ($entry['commit'] !== null) {
                ($entry['commit'])();
            }
        }
    }

    /**
     * Handle a rolled back transaction (any level).
     */
    public function rolledBack(TransactionRolledBack $event): void
    {
        $name = (string) $event->connectionName;
        $level = $event->connection->transactionLevel();

        $this->ended($name, $level);
        $this->discardAbove($name, $level);
    }

    /**
     * Drop the callbacks registered above a level, running their rollback callbacks.
     */
    private function discardAbove(string $name, int $level): void
    {
        if (! isset($this->pending[$name])) {
            return;
        }

        $kept = [];
        $discarded = [];

        foreach ($this->pending[$name] as $entry) {
            if ($entry['level'] > $level) {
                $discarded[] = $entry;
            } else {
                $kept[] = $entry;
            }
        }

        if ($kept === []) {
            unset($this->pending[$name]);
        } else {
            $this->pending[$name] = $kept;
        }

        foreach ($discarded as $entry) {
            if ($entry['rollback'] !== null) {
                ($entry['rollback'])();
            }
        }
    }

    /**
     * Determine whether callbacks for a connection at a level wait for its transaction events.
     */
    private function tracks(string $name, int $level): bool
    {
        $seen = $this->seen[$name] ?? 0;

        if ($level > $seen) {
            // The levels opened since the last event began without one.
            $this->base[$name] = $level;
            $this->seen[$name] = $level;
        } elseif ($level < $seen) {
            // The levels above ended without an event.
            $this->ended($name, $level);
        }

        return $level > ($this->base[$name] ?? 0);
    }

    /**
     * The connection is at a level: the levels opened without an event above it ended.
     */
    private function lower(string $name, int $level): int
    {
        if (! isset($this->base[$name])) {
            return 0;
        }

        return $this->base[$name] = min($this->base[$name], $level);
    }

    /**
     * A transaction ended at a level: return the levels still opened without an event.
     */
    private function ended(string $name, int $level): int
    {
        $this->seen[$name] = $level;

        return $this->lower($name, $level);
    }

    private function push(ConnectionInterface $connection, ?Closure $commit, ?Closure $rollback): void
    {
        $name = self::name($connection);
        $this->discardAbove($name, $connection->transactionLevel());

        $this->pending[$name][] = [
            'level' => $connection->transactionLevel(),
            'commit' => $commit,
            'rollback' => $rollback,
        ];
    }

    private static function name(ConnectionInterface $connection): string
    {
        return $connection instanceof Connection ? (string) $connection->getName() : '';
    }
}
