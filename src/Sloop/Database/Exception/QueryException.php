<?php

declare(strict_types=1);

namespace Sloop\Database\Exception;

use Throwable;

/**
 * Thrown when a SQL query fails at execution time.
 *
 * Carries the SQL statement and bound parameters in addition to the
 * connection / SQLSTATE / driver code inherited from DatabaseException.
 */
class QueryException extends DatabaseException
{
    /**
     * Create a new query exception.
     *
     * @param  string                   $message        Error message
     * @param  string                   $sql            Failed SQL statement
     * @param  array<int|string, mixed> $bindings       Bound parameters, or '[redacted]' for each when the pool's log_bindings is false
     * @param  string                   $connectionName Connection name
     * @param  string|null              $sqlState       SQLSTATE code
     * @param  int|null                 $driverCode     Driver error code
     * @param  Throwable|null           $previous       Previous exception for chaining
     * @return void
     */
    public function __construct(
        string $message = '',
        /**
         * The SQL statement that failed.
         */
        public protected(set) string $sql = '',
        /**
         * Bound parameters for the failed query. Each value reads '[redacted]' when the pool's log_bindings is false.
         * The message and the chained PDOException can still carry a value the server put there.
         */
        public protected(set) array $bindings = [],
        string $connectionName = '',
        ?string $sqlState = null,
        ?int $driverCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $connectionName, $sqlState, $driverCode, $previous);
    }
}
