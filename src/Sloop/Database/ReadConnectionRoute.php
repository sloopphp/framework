<?php

declare(strict_types=1);

namespace Sloop\Database;

use Closure;
use SensitiveParameter;
use Sloop\Database\Exception\DatabaseConfigException;
use Sloop\Database\Exception\DatabaseConnectionException;
use Sloop\Database\Exception\DatabaseException;

/**
 * A route that asks a pool for its read connection each time it is used.
 *
 * ConnectionManager::select() hands this over. Every call goes back through
 * ConnectionManager::connection(writable: false), so what that method decides
 * per call decides where the statement runs — an open transaction on the
 * primary wins over the read route. What it decides once per pool it keeps:
 * the replica is chosen on the first read and reused until its connection is
 * lost (a statement fails with a connection error, or
 * ConnectionManager::probeReplicas() finds its server down), so the selector
 * and the dead-replica cache do not run again here until then.
 *
 * @internal Built by ConnectionManager::select().
 */
final readonly class ReadConnectionRoute implements ConnectionRoute
{
    /**
     * Bind the route to the pool it reads from.
     *
     * @param ConnectionManager $connections Manager owning the pool to read from
     */
    public function __construct(private ConnectionManager $connections)
    {
    }

    /**
     * Ask the pool for the connection its read route currently points at.
     *
     * @return Connection
     * @throws DatabaseConfigException     When the default pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException When max_connection_attempts is exhausted on the replica path
     * @throws DatabaseException           When a persistent primary carries a residual transaction that cannot be rolled back
     */
    public function connection(): Connection
    {
        return $this->connections->connection(writable: false);
    }

    /**
     * Run the read on the pool's read connection, once more on another replica if the connection is lost.
     *
     * Only a read that fails with a connection error is run again, and only
     * once, on another replica. The primary never takes it over: a statement
     * that breaks its connection would break the primary's too. A connection
     * that stays the one handed out, such as one inside a transaction, is not
     * run on again; there, and when no other replica can be reached, the
     * failure is thrown as it is.
     *
     * @template T
     * @param  Closure(Connection): T      $read Read to run
     * @return T
     * @throws DatabaseConfigException     When the default pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException When no connection can be obtained, or the read fails because the connection is lost and no other replica can be reached
     * @throws DatabaseException           When the read fails, or a persistent primary carries a residual transaction that cannot be rolled back
     */
    public function runRead(#[SensitiveParameter] Closure $read): mixed
    {
        $connection = $this->connection();

        try {
            return $read($connection);
        } catch (DatabaseConnectionException $e) {
            // The pool keeps handing out a connection that is still inside a
            // transaction, so a read in a transaction finds no other one here.
            $next = $this->connections->otherReplicaForRetry($connection);

            if ($next === null) {
                throw $e;
            }

            return $read($next);
        }
    }
}
