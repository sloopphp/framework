<?php

declare(strict_types=1);

namespace Sloop\Database;

use Closure;
use SensitiveParameter;
use Sloop\Database\Exception\DatabaseConfigException;
use Sloop\Database\Exception\DatabaseConnectionException;
use Sloop\Database\Exception\DatabaseException;

/**
 * A route that asks a pool for its primary each time it is used.
 *
 * ConnectionManager::delete() hands this over. A write has no replica to
 * choose between, so what this buys is the same thing the read route does:
 * the connection is decided when the statement runs. A builder made before a
 * transaction opened runs inside it, and one made while a pool was still
 * unconnected does not open anything until it is executed.
 *
 * @internal Built by ConnectionManager::insert(), update() and delete().
 */
final readonly class WriteConnectionRoute implements ConnectionRoute
{
    /**
     * Bind the route to the pool it writes to.
     *
     * @param ConnectionManager $connections Manager owning the pool to write to
     */
    public function __construct(private ConnectionManager $connections)
    {
    }

    /**
     * Ask the pool for its primary connection.
     *
     * @return Connection
     * @throws DatabaseConfigException     When the default pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException When the connection cannot be obtained
     * @throws DatabaseException           When a persistent primary carries a residual transaction that cannot be rolled back
     */
    public function connection(): Connection
    {
        return $this->connections->connection(writable: true);
    }

    /**
     * Run the write-side read on the pool's primary.
     *
     * @template T
     * @param  Closure(Connection): T      $read Read to run
     * @return T
     * @throws DatabaseConfigException     When the default pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException When the connection cannot be obtained
     * @throws DatabaseException           When the read fails, or a persistent primary carries a residual transaction that cannot be rolled back
     */
    public function runRead(#[SensitiveParameter] Closure $read): mixed
    {
        return $read($this->connection());
    }
}
