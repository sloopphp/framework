<?php

declare(strict_types=1);

namespace Sloop\Database;

use Closure;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Sloop\Database\Config\ConnectionConfigResolver;
use Sloop\Database\Config\PoolConfig;
use Sloop\Database\Config\SealedPasswords;
use Sloop\Database\Config\ValidatedConfig;
use Sloop\Database\Exception\DatabaseConfigException;
use Sloop\Database\Exception\DatabaseConnectionException;
use Sloop\Database\Exception\DatabaseException;
use Sloop\Database\Factory\ConnectionFactory;
use Sloop\Database\Query\Delete;
use Sloop\Database\Query\Expression;
use Sloop\Database\Query\FunctionCall;
use Sloop\Database\Query\Grammar;
use Sloop\Database\Query\Insert;
use Sloop\Database\Query\Select;
use Sloop\Database\Query\Update;
use Sloop\Database\Query\WindowExpression;
use Sloop\Database\Replica\DeadReplicaCache;
use Sloop\Database\Replica\ReplicaSelectorRegistry;

/**
 * Lazily creates and caches database connections from pool configurations.
 *
 * Each `connections.<name>` config entry is interpreted as a pool definition
 * (primary + optional replica list + pool-level behavior keys) via
 * ConnectionConfigResolver::validatePool(). Connections are built through
 * the injected ConnectionFactory the first time they are requested and
 * cached so that a pool's primary and replica connections are each held until a connection
 * error leaves them lost with no transaction still in use.
 *
 * connection() routing:
 * - $writable === true  → primary
 * - $writable === false → replica (dead-cache filter → ReplicaSelector → ping
 *                                  → record on failure → next → primary fallback
 *                                  → throw on max_connection_attempts exhaustion)
 * - $writable === null  → primary (the manager does not read the statement to
 *                                  decide, so a read reaches a replica only by
 *                                  asking for one)
 *
 * select() starts a SELECT builder that asks connection(writable: false) when
 * it runs, so a read can name its route without passing the flag. Which parts
 * of the routing above are decided again per statement and which are settled
 * once per pool is described on ReadConnectionRoute.
 *
 * Empty `read` list collapses replica routing to the primary so single-pool
 * setups keep working without reconfiguration.
 *
 * probeReplicas() complements the per-request lazy detection by actively
 * connecting to every replica and refreshing the dead cache for failures.
 * Healthy probes never clear existing dead marks (recovery is bound by the
 * cache TTL), so it is best run from cron to warm the negative cache ahead
 * of request traffic rather than as a recovery mechanism.
 */
final class ConnectionManager
{
    /**
     * Driver default port, used to normalize dead-cache keys when the config
     * omits `port`. Without this, `host` and `host + port: 3306` would track
     * the same physical server under two different keys.
     *
     * @var int
     */
    private const int DEFAULT_MYSQL_PORT = 3306;

    /**
     * Driver error codes that indicate a pool-specific failure (in addition
     * to SQLSTATE 28000 auth failures): the pool's user lacks access to its
     * database (1044) or the configured database does not exist (1049).
     * Both report SQLSTATE 42000, not 28000.
     *
     * @var list<int>
     */
    private const array POOL_SPECIFIC_ERROR_CODES = [1044, 1049];

    /**
     * Validated pool configs keyed by pool name.
     *
     * @var array<string, PoolConfig>
     */
    private array $pools = [];

    /**
     * Cached primary Connection instances keyed by pool name.
     *
     * @var array<string, Connection>
     */
    private array $primaryConnections = [];

    /**
     * Cached replica Connection instances keyed by pool name.
     *
     * Replica selection runs once per pool until the held connection is lost:
     * once a healthy replica is found, subsequent connection(writable: false)
     * calls reuse it, until a statement on it fails with a connection error or a
     * probeReplicas() finds it down, and its transaction, if any, is closed.
     *
     * @var array<string, Connection>
     */
    private array $replicaConnections = [];

    /**
     * Config of the replica each cached replica Connection was opened to, keyed by pool name.
     *
     * @var array<string, ValidatedConfig>
     */
    private array $replicaEndpoints = [];

    /**
     * What the persistent Connections of one server session know in common, each with a config that opens the session.
     *
     * PDO hands out one persistent handle per DSN, username and password, so
     * two Connections built from configs with the same three share a server
     * session. Not keyed by a hash of the three: a dump would show it, and a
     * weak password can be found by hashing guesses.
     *
     * @var list<array{ValidatedConfig, SharedSession}>
     */
    private array $sharedSessions = [];

    /**
     * Pool configurations indexed by pool name, with the passwords sealed.
     *
     * @var array<string, array<string, mixed>>
     */
    private readonly array $configs;

    /**
     * Construct a new ConnectionManager.
     *
     * @param string                              $defaultName      Pool name to return from connection()
     * @param array<string, array<string, mixed>> $configs          Pool configurations indexed by pool name
     * @param ConnectionFactory                   $factory          Builds Connection instances from validated configs
     * @param ReplicaSelectorRegistry             $replicaSelectors Maps each pool's `replica_selector` identifier to its strategy
     * @param DeadReplicaCache                    $deadCache        Negative cache for replicas that recently failed to connect
     * @param LoggerInterface|null                $logger           PSR-3 logger injected into each created Connection (typically the `database` channel); null disables query logging
     */
    public function __construct(
        private readonly string $defaultName,
        #[SensitiveParameter]
        array $configs,
        private readonly ConnectionFactory $factory,
        private readonly ReplicaSelectorRegistry $replicaSelectors,
        private readonly DeadReplicaCache $deadCache,
        private readonly ?LoggerInterface $logger = null,
    ) {
        // Not array_map(): the trace of a config that is not an array would show the arguments of array_map().
        $sealed = [];
        foreach ($configs as $name => $config) {
            $sealed[$name] = SealedPasswords::seal($config);
        }
        $this->configs = $sealed;
    }

    /**
     * Return the default pool's connection, routing to primary or replica based on $writable.
     *
     * Once the cached primary Connection is in a transaction, every subsequent
     * call (regardless of $writable) returns that primary so that reads inside
     * a write transaction stay consistent with the in-flight changes. Routing
     * resumes the normal $writable rules after commit() / rollback() leaves
     * inTransaction() == false, or once a connection error has left the
     * primary lost and its transaction over.
     *
     * @param  bool|null                   $writable true → primary; false → replica with primary fallback;
     *                                               null → primary (the manager does not read the statement, so a
     *                                               read reaches a replica only by asking for one or via select())
     * @return Connection                  Lazy-created, cached Connection
     * @throws DatabaseConfigException     When the default pool name is not defined or its config is malformed
     * @throws DatabaseConnectionException When max_connection_attempts is exhausted on the replica path
     * @throws DatabaseException           When a persistent primary carries a residual transaction that cannot be rolled back
     */
    public function connection(?bool $writable = null): Connection
    {
        if ($this->primaryInTransaction($this->defaultName)) {
            return $this->primaryConnections[$this->defaultName];
        }

        if ($writable === false) {
            return $this->getReplicaConnection($this->defaultName);
        }

        return $this->getPrimaryConnection($this->defaultName);
    }

    /**
     * Return the connection another replica would read on after $failed failed, or null when there is none.
     *
     * Null for a read that stays where it is: inside a transaction on the
     * primary, on a connection that is still in use (an open transaction, a
     * refusal rather than a loss), on a pool without replicas, or when the only
     * replica reachable is the one $failed ran on. The primary is never offered,
     * and its connection is not opened to find out.
     *
     * @internal Called by ReadConnectionRoute::runRead().
     *
     * @param  Connection              $failed Connection the read just failed on
     * @return Connection|null         The connection to run the read on once more
     * @throws DatabaseConfigException When the default pool name is not defined or its config is malformed
     */
    public function otherReplicaForRetry(Connection $failed): ?Connection
    {
        $name = $this->defaultName;

        if ($this->primaryInTransaction($name)) {
            return null;
        }

        $from = ($this->replicaConnections[$name] ?? null) === $failed ? $this->replicaEndpoints[$name] : null;

        try {
            $next = $this->getReplicaConnection($name, allowPrimary: false);
        } catch (DatabaseConnectionException) {
            return null;
        }

        if ($next === $failed || ($from !== null && $this->sameServer($from, $this->replicaEndpoints[$name]))) {
            return null;
        }

        return $next;
    }

    /**
     * Start a SELECT on the default pool's read route.
     *
     * The route is resolved when the statement runs rather than here: execute()
     * asks connection(writable: false) at that moment. A builder started before
     * begin() and executed inside the transaction therefore runs on the primary
     * and sees the transaction's own changes, and one started while the
     * transaction was open goes back to the read route once it has ended.
     * Nothing about where the builder came from decides where it runs.
     *
     * Compiling needs no connection, so toSql() and toBindings() answer without
     * opening one. toRawSql() opens one, because the quoting is the driver's.
     *
     * A column may be given as a pair of what to select and the name to return
     * it under, written `[$column, $name]`.
     *
     * @param  string|Expression|WindowExpression|FunctionCall|array<int|string, mixed>|Select ...$columns Columns to select, each on its own or paired with a name; none selects every column
     * @return Select                                                                          Builder for the statement
     * @throws DatabaseConfigException                                                         When the default pool name is not defined or its config is malformed
     * @throws InvalidArgumentException                                                        When a statement is given without a name, a pair is not two elements or is not a list, its name is not a string or not a single name, what it selects cannot be selected, or the grammar writes no such window function or aggregate
     */
    public function select(string|Expression|WindowExpression|FunctionCall|array|Select ...$columns): Select
    {
        return new Select(
            new ReadConnectionRoute($this),
            $this->grammarFor($this->resolvePool($this->defaultName)),
            ...$columns,
        );
    }

    /**
     * Start a DELETE on the default pool's primary.
     *
     * The connection is resolved when the statement runs rather than here, as
     * it is for select(). A write goes to the primary either way, so what the
     * late resolution buys is that a builder made before begin() takes part in
     * the transaction that opened after it.
     *
     * @param  string                  $table Table to delete from, optionally schema qualified
     * @return Delete                  Builder for the statement
     * @throws DatabaseConfigException When the default pool name is not defined or its config is malformed
     */
    public function delete(string $table): Delete
    {
        return new Delete(
            new WriteConnectionRoute($this),
            $this->grammarFor($this->resolvePool($this->defaultName)),
            $table,
        );
    }

    /**
     * Start an UPDATE on the default pool's primary.
     *
     * The connection is resolved when the statement runs rather than here, as
     * it is for delete().
     *
     * @param  string                  $table Table to update, optionally schema qualified
     * @return Update                  Builder for the statement
     * @throws DatabaseConfigException When the default pool name is not defined or its config is malformed
     */
    public function update(string $table): Update
    {
        return new Update(
            new WriteConnectionRoute($this),
            $this->grammarFor($this->resolvePool($this->defaultName)),
            $table,
        );
    }

    /**
     * Start an INSERT on the default pool's primary.
     *
     * The connection is resolved when the statement runs rather than here, as
     * it is for update().
     *
     * @param  string                  $table Table to insert into, optionally schema qualified
     * @return Insert                  Builder for the statement
     * @throws DatabaseConfigException When the default pool name is not defined or its config is malformed
     */
    public function insert(string $table): Insert
    {
        return new Insert(
            new WriteConnectionRoute($this),
            $this->grammarFor($this->resolvePool($this->defaultName)),
            $table,
        );
    }

    /**
     * Quote a column name the way the builders of a pool do.
     *
     * The pool decides the answer, since the table prefix is what it adds. See
     * Connection::quoteIdentifier() for when a name has to be quoted by hand
     * rather than named to a builder. No connection is opened.
     *
     * @param  string                   $identifier Column name, optionally qualified ('users.id')
     * @param  string|null              $name       Pool whose prefix applies; the default pool when omitted
     * @return string                   Backtick-quoted name, with the table prefix applied
     * @throws DatabaseConfigException  When the pool name is not defined or its config is malformed
     * @throws InvalidArgumentException When a segment is empty, the name has more than three segments, or `*` stands where it has no meaning
     */
    public function quoteIdentifier(string $identifier, ?string $name = null): string
    {
        return $this->grammarFor($this->resolvePool($name ?? $this->defaultName))->quoteIdentifier($identifier);
    }

    /**
     * Quote a table name the way the builders of a pool do.
     *
     * The pool decides the answer, since the table prefix is what it adds. See
     * Connection::quoteTable() for how this differs from quoteIdentifier(). No
     * connection is opened.
     *
     * @param  string                   $table Table name, optionally schema qualified ('reporting.users')
     * @param  string|null              $name  Pool whose prefix applies; the default pool when omitted
     * @return string                   Backtick-quoted name, with the table prefix applied
     * @throws DatabaseConfigException  When the pool name is not defined or its config is malformed
     * @throws InvalidArgumentException When a segment is empty or the name has more than two segments
     */
    public function quoteTable(string $table, ?string $name = null): string
    {
        return $this->grammarFor($this->resolvePool($name ?? $this->defaultName))->quoteTable($table);
    }

    /**
     * Write many rows to the default pool's primary in chunks.
     *
     * Unlike insert(), which hands back a builder that resolves a connection
     * when it runs, this writes as it is called and so asks for the primary
     * here. See Connection::insertChunked() for what the arguments mean.
     *
     * @param  string                      $table       Table to insert into, optionally schema qualified
     * @param  iterable<array-key, mixed>  $rows        Rows, each a column-name-to-value array
     * @param  int                         $chunkSize   Rows per INSERT
     * @param  bool                        $atomicBatch Whether to wrap the whole call in one transaction
     * @param  Closure(int, int):void|null $onProgress  Called after each chunk with rows written so far and the chunk index
     * @return int                         Number of rows written
     * @throws InvalidArgumentException    When $chunkSize is below 1, an identifier is malformed, an element is not a row, a row names no column, or a row names different columns than the first
     * @throws DatabaseConfigException     When the default pool name is not defined or its config is malformed
     * @throws DatabaseConnectionException When the connection cannot be obtained
     * @throws DatabaseException           When a statement fails, or a transaction cannot be started, committed or rolled back
     *
     * @noinspection PhpDocMissingThrowsInspection — callback-thrown exceptions rethrown unchanged per coding-standards
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function insertChunked(
        string $table,
        #[SensitiveParameter]
        iterable $rows,
        int $chunkSize = 1000,
        bool $atomicBatch = true,
        ?Closure $onProgress = null,
    ): int {
        return $this->connection(writable: true)->insertChunked($table, $rows, $chunkSize, $atomicBatch, $onProgress);
    }

    /**
     * Whether the cached primary connection of a pool has a transaction open that is still in use.
     *
     * A connection a connection error has left lost, whose transaction is
     * over, does not count: inTransaction() keeps answering true on it, also
     * after a rollback that failed.
     *
     * @param  string $name Pool name
     * @return bool
     */
    private function primaryInTransaction(string $name): bool
    {
        $primary = $this->primaryConnections[$name] ?? null;

        return $primary !== null && $primary->inTransaction() && !$primary->isLostAndFinished();
    }

    /**
     * Return the cached primary Connection or build it on first access.
     *
     * A cached connection is let go once a connection error has left it lost
     * and its transaction is over, and a new one is built in its place.
     * The statement that met the error is not run again.
     *
     * @param  string                      $name Pool name
     * @return Connection
     * @throws DatabaseConfigException     When the name is undefined or config is malformed
     * @throws DatabaseConnectionException When the underlying PDO connection fails
     * @throws DatabaseException           When a persistent connection carries a residual transaction that cannot be rolled back
     */
    private function getPrimaryConnection(string $name): Connection
    {
        if (isset($this->primaryConnections[$name]) && $this->primaryConnections[$name]->isLostAndFinished()) {
            unset($this->primaryConnections[$name]);
        }

        if (!isset($this->primaryConnections[$name])) {
            $pool = $this->resolvePool($name);

            $connection = $this->factory->make($pool->primary, $name, $pool->persistent);
            $this->applySharedSession($connection, $pool->primary, $pool);
            $this->applyLogger($connection, $pool);
            $this->applyBindingRedaction($connection, $pool);
            $this->applyQueryTimeout($connection, $pool);
            $this->applyGrammar($connection, $pool);
            $this->applyCastMode($connection, $pool);
            $this->applyStrictMode($connection, $pool);
            $this->recoverResidualTransaction($connection, $pool);
            $this->primaryConnections[$name] = $connection;
        }

        return $this->primaryConnections[$name];
    }

    /**
     * Return the cached replica Connection, or run the selection loop on first access.
     *
     * Selection flow:
     * 1. Filter out replicas marked dead in the cache; the one whose held
     *    connection was just lost is tried only after the others
     * 2. ReplicaSelector picks one of the survivors
     * 3. Connect via ConnectionFactory; if health_check is on, verify with
     *    Connection::ping(); on persistent pools, roll back a residual transaction
     * 4. On failure: record dead (auth → markPoolDead, otherwise markServerDead)
     *    and remove the candidate; loop until success, candidates exhausted,
     *    or max_connection_attempts reached
     * 5. When all replicas fail and attempts remain, fall back to primary
     *    (unless $allowPrimary is false)
     * 6. If no healthy connection is found, throw DatabaseConnectionException
     *    with cumulative per-attempt error details
     *
     * @param  string                      $name         Pool name
     * @param  bool                        $allowPrimary Whether the primary may stand in when no replica can be reached
     * @return Connection
     * @throws DatabaseConfigException     When the name is undefined or config is malformed
     * @throws DatabaseConnectionException When all attempts (replica + fallback) fail
     */
    private function getReplicaConnection(string $name, bool $allowPrimary = true): Connection
    {
        $held = $this->replicaConnections[$name] ?? null;

        if ($held?->isLostAndFinished() === false) {
            return $held;
        }

        // No transaction is left to finish on a lost connection: choose again, this once with its
        // replica last. A lost connection does not say the server is down, so nothing is marked.
        $lost = $this->releaseHeldReplica($name);
        $pool = $this->resolvePool($name);

        if ($pool->replicas === []) {
            // No replicas configured → primary doubles as the read endpoint.
            return $this->getPrimaryConnection($name);
        }

        [$candidates, $errors]         = $this->partitionByDeadCache($pool);
        [$candidates, $lastCandidates] = $this->setLostReplicaLast($candidates, $lost);
        $attempts = 0;

        while (($candidates !== [] || $lastCandidates !== []) && $attempts < $pool->maxConnectionAttempts) {
            if ($candidates === []) {
                [$candidates, $lastCandidates] = [$lastCandidates, []];
            }

            $index  = $this->replicaSelectors->get($pool->replicaSelector)->pick($candidates);
            $picked = $candidates[$index];
            $attempts++;

            try {
                return $this->openReplica($picked, $name, $pool);
            } catch (DatabaseException $e) {
                $errors[] = $this->formatAttemptError($picked, $e);
                $this->recordReplicaFailure($pool, $picked, $e);
                array_splice($candidates, $index, 1);
            }
        }

        if ($allowPrimary && $attempts < $pool->maxConnectionAttempts) {
            try {
                return $this->getPrimaryConnection($name);
            } catch (DatabaseException $e) {
                $errors[] = $this->formatAttemptError($pool->primary, $e);
            }
        }

        throw new DatabaseConnectionException(
            'Failed to obtain a read connection for pool [' . $name . '] (replica + primary fallback exhausted): ' . implode(' | ', $errors),
            $name,
        );
    }

    /**
     * Open a connection to one replica, check it, and hold it as the pool's read connection.
     *
     * @param  ValidatedConfig   $replica Replica to connect to
     * @param  string            $name    Pool name
     * @param  PoolConfig        $pool    Pool config the connection is set up from
     * @return Connection
     * @throws DatabaseException When connecting, the health check or the rollback of a residual transaction fails
     */
    private function openReplica(ValidatedConfig $replica, string $name, PoolConfig $pool): Connection
    {
        $connection = $this->factory->make($replica, $name, $pool->persistent);
        $this->applySharedSession($connection, $replica, $pool);
        $this->applyLogger($connection, $pool);
        $this->applyBindingRedaction($connection, $pool);
        $this->applyQueryTimeout($connection, $pool);
        $this->applyGrammar($connection, $pool);
        $this->applyCastMode($connection, $pool);
        $this->applyStrictMode($connection, $pool);

        if ($pool->healthCheck) {
            $connection->ping();
        }

        $this->recoverResidualTransaction($connection, $pool);
        $this->replicaConnections[$name] = $connection;
        $this->replicaEndpoints[$name]   = $replica;

        return $connection;
    }

    /**
     * Forget the held replica connection and return the replica it was opened to.
     *
     * @param  string               $name Pool name
     * @return ValidatedConfig|null The replica the connection was opened to, or null when none was held
     */
    private function releaseHeldReplica(string $name): ?ValidatedConfig
    {
        $endpoint = $this->replicaEndpoints[$name] ?? null;
        unset($this->replicaConnections[$name], $this->replicaEndpoints[$name]);

        return $endpoint;
    }

    /**
     * Split the candidates into those to try first and the lost replica, to try after them.
     *
     * @param  list<ValidatedConfig>                                     $candidates Replicas still to try
     * @param  ValidatedConfig|null                                      $lost       Replica whose held connection was just lost
     * @return array{0: list<ValidatedConfig>, 1: list<ValidatedConfig>} [replicas to try first, the lost replica if it is among them]
     */
    private function setLostReplicaLast(array $candidates, ?ValidatedConfig $lost): array
    {
        $isLost = fn (ValidatedConfig $c): bool => $lost !== null && $this->sameServer($lost, $c);

        return [
            array_values(array_filter($candidates, static fn (ValidatedConfig $c): bool => !$isLost($c))),
            array_values(array_filter($candidates, $isLost)),
        ];
    }

    /**
     * Actively connect to every replica in a pool and report each result.
     *
     * Each replica is built via the ConnectionFactory and verified with
     * Connection::ping(); failures at either step are recorded in the dead
     * cache identically to a request-time miss (auth → markPoolDead, anything
     * else → markServerDead). Existing dead marks are not cleared on a healthy
     * probe — recovery still depends on the cache TTL — and the dead-cache
     * filter is intentionally bypassed so operators can see when a previously
     * marked replica has recovered. Probe connections are not cached on the
     * manager. A replica connection already cached by a previous
     * connection(writable: false) call to a replica the probe finds down is
     * not handed out again: the next call chooses another replica. While that
     * connection is inside a transaction it stays until commit() or rollback()
     * has been called on it.
     *
     * @param  string|null             $name Pool to probe; defaults to the configured default pool
     * @return array<string, bool>     host:port → true (probe succeeded) | false (probe failed)
     * @throws DatabaseConfigException When the pool is undefined or its config is malformed
     */
    public function probeReplicas(?string $name = null): array
    {
        $poolName = $name ?? $this->defaultName;
        $pool     = $this->resolvePool($poolName);
        $results  = [];

        foreach ($pool->replicas as $replica) {
            $key = $replica->host . ':' . ($replica->port ?? self::DEFAULT_MYSQL_PORT);

            try {
                // Probe connections are short-lived and not reused across requests, so they
                // never use ATTR_PERSISTENT — opening one would just leak a slot in the
                // server-side persistent pool. Same rationale as skipping applyLogger /
                // applyQueryTimeout / applyGrammar below.
                $connection = $this->factory->make($replica, $poolName, false);
                $connection->ping();
                $results[$key] = true;
            } catch (DatabaseException $e) {
                $this->recordReplicaFailure($pool, $replica, $e);
                $results[$key] = false;

                if (isset($this->replicaEndpoints[$poolName]) && $this->sameServer($this->replicaEndpoints[$poolName], $replica)) {
                    $this->replicaConnections[$poolName]->markLost();
                }
            }
        }

        return $results;
    }

    /**
     * Tell a persistent Connection which others run on the same server session.
     *
     * The session is told apart the way PDO tells persistent handles apart: by
     * DSN, username and password, and not by the options or by whether two
     * hosts are spelled alike. Two spellings of one server are two handles to
     * PDO and so two here, which can only leave a Connection without the
     * knowledge it would share, never give it a session it does not run on.
     * Probe connections built by probeReplicas() are not given one, because
     * they are not persistent and run no statement of the caller's.
     *
     * @param  Connection      $connection Newly built Connection that has not yet run a statement
     * @param  ValidatedConfig $config     Config the Connection was built from
     * @param  PoolConfig      $pool       Pool config supplying the persistent flag
     * @return void
     */
    private function applySharedSession(Connection $connection, ValidatedConfig $config, PoolConfig $pool): void
    {
        if (!$pool->persistent) {
            return;
        }

        foreach ($this->sharedSessions as [$opened, $session]) {
            if (self::opensSameSession($opened, $config)) {
                $connection->shareSession($session);

                return;
            }
        }

        $session                = new SharedSession();
        $this->sharedSessions[] = [$config, $session];
        $connection->shareSession($session);
    }

    /**
     * Whether PDO gives two persistent connections the same handle.
     *
     * @param  ValidatedConfig $one   Config of one connection
     * @param  ValidatedConfig $other Config of the other connection
     * @return bool
     */
    private static function opensSameSession(ValidatedConfig $one, ValidatedConfig $other): bool
    {
        return ConnectionConfigResolver::resolveDsn($one) === ConnectionConfigResolver::resolveDsn($other)
            && ($one->username ?? '') === ($other->username ?? '')
            && ($one->password ?? '') === ($other->password ?? '');
    }

    /**
     * Wire the configured logger and pool-derived LoggingOptions into a fresh Connection.
     *
     * Skipped when no logger was provided to the manager, so test-only usage
     * stays untouched. Probe connections built by probeReplicas() are
     * intentionally not routed through this helper because they are transient
     * and never serve queries.
     *
     * @param  Connection $connection Newly built Connection that has not yet been cached
     * @param  PoolConfig $pool       Pool config providing the logging behavior settings
     * @return void
     */
    private function applyLogger(Connection $connection, PoolConfig $pool): void
    {
        if ($this->logger === null) {
            return;
        }

        $connection->setLogger(
            $this->logger,
            new LoggingOptions(
                logBindings:          $pool->logBindings,
                logAllQueries:        $pool->logAllQueries,
                slowQueryThresholdMs: $pool->slowQueryThresholdMs,
            ),
        );
    }

    /**
     * Keep bound values out of query exceptions when the pool's `log_bindings` is false.
     *
     * Applied with or without a logger: an exception leaves the framework even
     * when nothing is logged.
     *
     * @param  Connection $connection Newly built Connection that has not yet been cached
     * @param  PoolConfig $pool       Pool config providing the logging behavior settings
     * @return void
     */
    private function applyBindingRedaction(Connection $connection, PoolConfig $pool): void
    {
        if (!$pool->logBindings) {
            $connection->redactExceptionBindings();
        }
    }

    /**
     * Forward the pool's query timeout into the Connection so it can lazy-apply on the first query.
     *
     * A persistent pool that configures no timeout has its session's timeout
     * set back to the server's default instead, since the session may carry
     * one left by another pool in an earlier request. A non-persistent pool
     * that configures none is left alone: its session starts at the default.
     * Probe connections built by probeReplicas() are intentionally bypassed:
     * they only run a `DO 1` ping and would just burn an extra round trip on
     * a dialect probe plus SET SESSION before being discarded.
     *
     * @param  Connection $connection Newly built Connection that has not yet executed a query
     * @param  PoolConfig $pool       Pool config supplying queryTimeoutMs and persistent
     * @return void
     */
    private function applyQueryTimeout(Connection $connection, PoolConfig $pool): void
    {
        if ($pool->queryTimeoutMs !== null) {
            $connection->setQueryTimeoutMs($pool->queryTimeoutMs);

            return;
        }

        if ($pool->persistent) {
            $connection->resetQueryTimeoutOnFirstQuery();
        }
    }

    /**
     * Hand the Connection a grammar carrying the pool's table prefix.
     *
     * The prefix belongs to the pool rather than to a single server, so it is
     * applied here instead of in the factory, and every connection of a pool —
     * primary or replica — writes the same table names. Probe connections built
     * by probeReplicas() are bypassed for the same reason as the logger: they
     * only send a `DO 1` and never carry a query builder.
     *
     * @param  Connection $connection Newly built Connection that has not yet been cached
     * @param  PoolConfig $pool       Pool config supplying the table prefix
     * @return void
     */
    private function applyGrammar(Connection $connection, PoolConfig $pool): void
    {
        $connection->setGrammar($this->grammarFor($pool));
    }

    /**
     * Hand the Connection the pool's conversion preset.
     *
     * Applied unconditionally rather than only when one is configured, because
     * a pool that converts nothing says so with Off rather than by leaving the
     * key out. Probe connections built by probeReplicas() are bypassed for the
     * same reason as the grammar: they send a `DO 1` and read no rows.
     *
     * @param  Connection $connection Newly built Connection that has not yet been cached
     * @param  PoolConfig $pool       Pool config supplying the conversion preset
     * @return void
     */
    private function applyCastMode(Connection $connection, PoolConfig $pool): void
    {
        $connection->setCastMode($pool->casts);
    }

    /**
     * Hand a new connection the pool's strict-mode setting.
     *
     * Applied to replicas as well as to the primary: nothing stops a write from
     * being run over a replica connection, so the guard has to travel with every
     * connection the pool hands out rather than with the write route.
     *
     * @param  Connection $connection Newly built Connection that has not yet been cached
     * @param  PoolConfig $pool       Pool config supplying the setting
     * @return void
     */
    private function applyStrictMode(Connection $connection, PoolConfig $pool): void
    {
        $connection->setStrictMode($pool->strictMode);
    }

    /**
     * Build the grammar a pool's statements are written with.
     *
     * The prefix is the only thing the grammar takes from the pool, so every
     * connection of a pool would produce the same one. That is what lets
     * select() hand a builder its grammar without connecting first.
     *
     * It also means select() no longer sees a grammar that setGrammar() put on
     * a connection afterwards, where before it read the resolved connection's.
     * The two ways of choosing a grammar therefore stay apart: setGrammar() for
     * the builders one connection starts, the pool config (its prefix) for the
     * builders the pool starts.
     *
     * No @throws: Grammar checks the prefix it is handed, but the config layer
     * has already checked it against the same pattern, and PrefixRuleAgreementTest
     * holds the two patterns to each other.
     *
     * @param  PoolConfig $pool Pool config supplying the table prefix
     * @return Grammar
     */
    private function grammarFor(PoolConfig $pool): Grammar
    {
        return new Grammar($pool->prefix);
    }

    /**
     * Roll back a transaction left open on a reused persistent connection.
     *
     * PDO::ATTR_PERSISTENT hands the same server session to the next request,
     * and PDO performs no cleanup of its own when the handle returns to the
     * pool: the PHP manual lists transactions and locks among the stateful
     * changes that may survive. A request that ended mid-transaction would
     * therefore leak its open transaction — and the rows it locked — into
     * whichever request picks the handle up next. Rolling back at acquisition
     * restores a clean session before the caller issues its first query.
     *
     * Non-persistent pools return immediately: a freshly opened session cannot
     * carry a transaction, so the check costs nothing there.
     *
     * The check cannot see a session that merely left `autocommit` disabled.
     * At acquisition time no statement has run yet, so the server has not
     * opened its implicit transaction and inTransaction() still reports false.
     * That class of leak is a documented limitation of persistent pools rather
     * than something this method can repair.
     *
     * @param  Connection        $connection Newly built Connection that has not yet been cached
     * @param  PoolConfig        $pool       Pool config providing the persistent flag and pool name
     * @return void
     * @throws DatabaseException When the rollback itself fails, leaving the session unusable
     */
    private function recoverResidualTransaction(Connection $connection, PoolConfig $pool): void
    {
        if (!$pool->persistent || !$connection->inTransaction()) {
            return;
        }

        if ($this->hasConnectionInTransaction()) {
            return;
        }

        $connection->rollback();
        $this->logger?->warning(
            'residual transaction detected on persistent connection; rolled back',
            ['connection_name' => $pool->name],
        );
    }

    /**
     * Report whether a Connection this manager already handed out is inside a transaction.
     *
     * PDO keys its persistent handles by DSN, username and password, so a pool
     * whose replica inherits the primary's connection settings gets one shared
     * server session for both routes. inTransaction() then reflects that shared
     * session, and a transaction the caller opened through the replica is
     * indistinguishable from one an earlier request left behind — rolling it
     * back would discard the caller's own uncommitted work.
     *
     * A transaction on an already-built Connection means the caller has one in
     * flight, so recovery stands down. On the first acquisition of a request
     * nothing is in flight, which is where a genuine leftover surfaces. A
     * Connection that a connection error has left lost, with its transaction
     * over, does not count: inTransaction() keeps answering true on it.
     *
     * The scan does not ask whether the two Connections reach the same session,
     * so it stands down on a pool whose replica is a separate server as well: a
     * genuine leftover on the primary survives while the caller is mid
     * transaction on the replica. Keeping the caller's uncommitted work is the
     * side to err on, and the surviving leftover joins the other stateful
     * carry-overs documented as a limitation of persistent pools.
     *
     * @return bool
     */
    private function hasConnectionInTransaction(): bool
    {
        foreach ([$this->primaryConnections, $this->replicaConnections] as $connections) {
            foreach ($connections as $existing) {
                if ($existing->inTransaction() && !$existing->isLostAndFinished()) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Resolve and validate the pool config for the given name.
     *
     * The result is kept, because select() resolves a pool for every builder
     * it starts and validation walks the primary and every replica entry.
     * Nothing it reads can change afterwards: the configs are readonly, the
     * validator is pure, and the selector registry is fixed at construction.
     * A name that fails to resolve caches nothing and fails again next time.
     *
     * @param  string                  $name Pool name
     * @return PoolConfig
     * @throws DatabaseConfigException When the name is undefined or config is malformed
     */
    private function resolvePool(string $name): PoolConfig
    {
        if (isset($this->pools[$name])) {
            return $this->pools[$name];
        }

        if (!\array_key_exists($name, $this->configs)) {
            throw new DatabaseConfigException(
                'Database connection [' . $name . '] is not defined.',
            );
        }

        $pool = ConnectionConfigResolver::validatePool($name, SealedPasswords::unseal($this->configs[$name]));

        // Fail before the read path is entered. Which identifiers are valid is
        // decided by the registry's contents, so config validation only checks
        // that the value is a string.
        $this->replicaSelectors->get($pool->replicaSelector);

        return $this->pools[$name] = $pool;
    }

    /**
     * Partition replicas into alive candidates and dead-cache skip messages.
     *
     * Skipped entries are recorded as preformatted error strings so they can be
     * appended to the cumulative diagnostic message that surfaces when every
     * connection attempt (replica + primary fallback) fails.
     *
     * @param  PoolConfig                                       $pool Pool config (provides replica list and pool name)
     * @return array{0: list<ValidatedConfig>, 1: list<string>} [alive in declaration order, skip messages]
     */
    private function partitionByDeadCache(PoolConfig $pool): array
    {
        $alive   = [];
        $skipped = [];
        foreach ($pool->replicas as $replica) {
            if ($this->deadCache->isDead($replica->host, $replica->port ?? self::DEFAULT_MYSQL_PORT, $pool->name)) {
                $skipped[] = $replica->host . ':' . ($replica->port ?? '?') . ' → skipped (dead-cache)';

                continue;
            }
            $alive[] = $replica;
        }

        return [$alive, $skipped];
    }

    /**
     * Mark a failed replica dead in the negative cache.
     *
     * Pool-specific failures — auth errors (SQLSTATE 28000) and per-database
     * access errors (driver codes 1044 / 1049) — only affect this pool's
     * credentials or database, so the per-pool key is used. Everything else
     * (TCP refused, server unreachable, DO 1 failure) implies the host itself
     * is unhealthy and goes to the shared key.
     *
     * @param  PoolConfig        $pool    Pool config (provides pool name and TTL)
     * @param  ValidatedConfig   $replica The replica that just failed
     * @param  DatabaseException $e       Failure thrown by the factory or ping()
     * @return void
     */
    private function recordReplicaFailure(PoolConfig $pool, ValidatedConfig $replica, DatabaseException $e): void
    {
        $port = $replica->port ?? self::DEFAULT_MYSQL_PORT;

        $poolSpecific = $e instanceof DatabaseConnectionException
            && ($e->sqlState === '28000' || \in_array($e->driverCode, self::POOL_SPECIFIC_ERROR_CODES, true));

        if ($poolSpecific) {
            $this->deadCache->markPoolDead($replica->host, $port, $pool->name, $pool->deadCacheTtlSeconds);

            return;
        }

        $this->deadCache->markServerDead($replica->host, $port, $pool->deadCacheTtlSeconds);
    }

    /**
     * Whether two replica configs name the same host and port.
     *
     * @param  ValidatedConfig $a One replica
     * @param  ValidatedConfig $b Another replica
     * @return bool
     */
    private function sameServer(ValidatedConfig $a, ValidatedConfig $b): bool
    {
        return $a->host === $b->host
            && ($a->port ?? self::DEFAULT_MYSQL_PORT) === ($b->port ?? self::DEFAULT_MYSQL_PORT);
    }

    /**
     * Format one failed attempt for the cumulative error message.
     *
     * @param  ValidatedConfig   $config Target host/port
     * @param  DatabaseException $e      Failure
     * @return string
     */
    private function formatAttemptError(ValidatedConfig $config, DatabaseException $e): string
    {
        return $config->host . ':' . ($config->port ?? '?') . ' → ' . $e->getMessage();
    }
}
