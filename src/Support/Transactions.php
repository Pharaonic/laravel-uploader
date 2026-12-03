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
     * Run the callback after the connection's outermost transaction commits.
     */
    public function afterCommit(ConnectionInterface $connection, Closure $callback): void
    {
        if (! $this->tracks($connection)) {
            $this->discardAbove(self::name($connection), 0);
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
        if ($this->tracks($connection)) {
            $this->push($connection, null, $callback);
        }
    }

    /**
     * Handle a transaction beginning (any level): earlier ones at that level or above have ended.
     */
    public function began(TransactionBeginning $event): void
    {
        $this->discardAbove((string) $event->connectionName, $event->connection->transactionLevel() - 1);
    }

    /**
     * Handle a committed transaction (any level).
     */
    public function committed(TransactionCommitted $event): void
    {
        $name = (string) $event->connectionName;
        $level = $event->connection->transactionLevel();

        // The transaction that committed was at $level + 1; anything above it ended unnoticed.
        $this->discardAbove($name, $level + 1);

        if (! isset($this->pending[$name])) {
            return;
        }

        if ($level > 0) {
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
        $this->discardAbove((string) $event->connectionName, $event->connection->transactionLevel());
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
     * Determine whether callbacks for the connection wait for its transaction events.
     */
    private function tracks(ConnectionInterface $connection): bool
    {
        // Connections made by Laravel's database manager carry the event dispatcher
        // whose transaction events the service provider listens to.
        return $connection->transactionLevel() > 0;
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
