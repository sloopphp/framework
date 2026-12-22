<?php

declare(strict_types=1);

namespace Sloop\Database;

use BcMath\Number;
use Closure;
use DateMalformedStringException;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;
use Psr\Log\LoggerInterface;
use RuntimeException;
use SensitiveParameter;
use SensitiveParameterValue;
use Sloop\Database\Exception\DatabaseConnectionException;
use Sloop\Database\Exception\DatabaseException;
use Sloop\Database\Exception\DeadlockException;
use Sloop\Database\Exception\ExceptionFactory;
use Sloop\Database\Exception\LockWaitTimeoutException;
use Sloop\Database\Query\Delete;
use Sloop\Database\Query\Expression;
use Sloop\Database\Query\FunctionCall;
use Sloop\Database\Query\Grammar;
use Sloop\Database\Query\Insert;
use Sloop\Database\Query\Select;
use Sloop\Database\Query\Update;
use Sloop\Database\Query\WindowExpression;
use Throwable;
use UnexpectedValueException;
use ValueError;

/**
 * PDO wrapper exposing sloop's database API.
 *
 * Provides raw execution (query/statement), transaction control with explicit
 * isolation levels and opt-in deadlock retry, and lazy server-dialect detection.
 *
 * sloop's minimum PDO defaults (EMULATE_PREPARES=false / ERRMODE_EXCEPTION /
 * FETCH_ASSOC / STRINGIFY_FETCHES=false) are applied by Connection::open().
 * Callers that inject a custom PDO are responsible for configuring equivalent
 * attributes themselves — the constructor does not mutate the injected PDO.
 */
final class Connection
{
    /**
     * Driver error codes of DatabaseConnectionException that do not mean the connection is lost.
     *
     * The server answered and refused: the account may not use the database
     * (1044), the credentials were refused (1045) or the database does not
     * exist (1049). A statement on a connection that is up, such as `USE` of
     * a database that is not there, can fail with these too.
     *
     * @var list<int>
     */
    private const array REFUSAL_ERROR_CODES = [1044, 1045, 1049];

    /**
     * sloop's minimum PDO attribute defaults applied by open().
     *
     * @var array<int, mixed>
     */
    private const array DEFAULT_PDO_OPTIONS = [
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_STRINGIFY_FETCHES  => false,
    ];

    /**
     * Drops an isolation level still pending in the session; sent only outside a transaction.
     *
     * The chain and release clauses are spelled out because the server's
     * completion_type setting would otherwise have a ROLLBACK open the next
     * transaction or close the connection.
     */
    private const string DISCARD_SQL = 'ROLLBACK AND NO CHAIN NO RELEASE';

    /**
     * Detected server dialect; populated lazily on first call to dialect().
     *
     * @var Dialect|null
     */
    private ?Dialect $dialect = null;

    /**
     * Raw server version string from SELECT VERSION(); populated lazily.
     *
     * @var string|null
     */
    private ?string $serverVersion = null;

    /**
     * PSR-3 logger injected by ConnectionManager via setLogger(); null until injected.
     *
     * @var LoggerInterface|null
     */
    private ?LoggerInterface $logger = null;

    /**
     * Per-connection logging behavior; replaced by setLogger() to match the configured pool settings.
     *
     * @var LoggingOptions
     */
    private LoggingOptions $loggingOptions;

    /**
     * Whether query exceptions carry placeholders instead of the bound values.
     *
     * @var bool
     */
    private bool $redactsExceptionBindings = false;

    /**
     * Whether this connection is known to be lost: a statement failed with a connection error, or a probe found its server down.
     */
    private bool $lost = false;

    /**
     * Whether commit() or rollback() has failed since begin() because the connection is lost.
     */
    private bool $transactionCloseFailed = false;

    /**
     * What this connection knows in common with the others that run on the same persistent server session.
     *
     * @var SharedSession|null
     */
    private ?SharedSession $sharedSession = null;

    /**
     * Grammar handed to every query builder this connection starts.
     *
     * Defaults to one without a table prefix; ConnectionManager replaces it
     * with one built from the pool configuration.
     *
     * @var Grammar
     */
    private Grammar $grammar;

    /**
     * How far fetched values are converted for statements run on this connection.
     *
     * Defaults to Off; ConnectionManager replaces it with the pool's setting,
     * and a single statement can be run under another mode without changing it.
     *
     * @var CastMode
     */
    private CastMode $castMode = CastMode::Off;

    /**
     * Whether a query builder refuses to run an UPDATE or DELETE with no WHERE clause.
     *
     * Defaults to off; ConnectionManager replaces it with the pool's setting.
     * A single statement can opt out of it through the builder that runs it.
     *
     * @var bool
     */
    private bool $strictMode = false;

    /**
     * Name of the table that records which migrations have run, before the table prefix.
     *
     * Defaults to `migrations`; ConnectionManager replaces it with the pool's setting.
     *
     * @var string
     */
    private string $migrationsTable = 'migrations';

    /**
     * Per-session query timeout in milliseconds; null disables it. Set via setQueryTimeoutMs().
     *
     * @var int|null
     */
    private ?int $queryTimeoutMs = null;

    /**
     * Whether the configured timeout has already been issued to the server on this connection.
     *
     * Toggled true after a successful SET SESSION (max_execution_time on MySQL,
     * max_statement_time on MariaDB) so subsequent queries skip the redundant
     * statement. Reset to false when setQueryTimeoutMs() or
     * resetQueryTimeoutOnFirstQuery() is called.
     *
     * @var bool
     */
    private bool $queryTimeoutApplied = false;

    /**
     * Whether a session with no timeout configured is set back to the server's default on the first query.
     *
     * A persistent connection keeps the session of an earlier request, and
     * with it any timeout a pool that sets one left there. A pool that sets
     * none would otherwise run under that leftover. Set by
     * resetQueryTimeoutOnFirstQuery() and cleared by setQueryTimeoutMs().
     *
     * @var bool
     */
    private bool $queryTimeoutResetPending = false;

    /**
     * Whether the session has been cleared of a pending level before its next statement.
     *
     * Also true once a connection turns out not to be persistent, which inherits
     * nothing, unless the flag below says it left a level pending itself. A
     * level another connection of the session failed to drop is dropped whatever
     * this says.
     *
     * @var bool
     */
    private bool $leftoverStateCleared = false;

    /**
     * Whether a ROLLBACK after a failed BEGIN has ever failed; the clearing then applies without persistence too.
     *
     * @var bool
     */
    private bool $pendingLevelNotDropped = false;

    /**
     * Construct with an already-configured PDO.
     *
     * @param PDO    $pdo            PDO instance with sloop's default attributes applied
     * @param string $connectionName Identifier surfaced in exception context and logs
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $connectionName = '',
    ) {
        $this->loggingOptions = new LoggingOptions();
        $this->grammar        = new Grammar();
    }

    /**
     * Start a SELECT statement over this connection.
     *
     * The builder is handed this connection's grammar, so the table prefix and
     * the dialect come from the pool the connection belongs to rather than from
     * the builder.
     *
     * A statement started here runs on this connection and has nothing left to
     * route, which is what separates it from ConnectionManager::select(): that
     * one leaves the choice between primary and replica until the statement
     * runs.
     *
     * A column may be given as a pair of what to select and the name to return
     * it under, written `[$column, $name]`.
     *
     * @param  string|Expression|WindowExpression|FunctionCall|array<int|string, mixed>|Select ...$columns Columns to select, each on its own or paired with a name; none selects every column
     * @return Select                                                                          Builder for the statement
     * @throws InvalidArgumentException                                                        When a statement is given without a name, a pair is not two elements or is not a list, its name is not a string or not a single name, what it selects cannot be selected, or the grammar writes no such window function or aggregate
     */
    public function select(string|Expression|WindowExpression|FunctionCall|array|Select ...$columns): Select
    {
        return new Select(new FixedConnectionRoute($this), $this->grammar, ...$columns);
    }

    /**
     * Start a DELETE statement over this connection.
     *
     * As with select(), the builder is handed this connection's grammar, so
     * the table prefix comes from the pool the connection belongs to, and the
     * statement runs on this connection with nothing left to route.
     *
     * @param  string $table Table to delete from, optionally schema qualified
     * @return Delete Builder for the statement
     */
    public function delete(string $table): Delete
    {
        return new Delete(new FixedConnectionRoute($this), $this->grammar, $table);
    }

    /**
     * Start an UPDATE statement over this connection.
     *
     * As with delete(), the builder is handed this connection's grammar, so
     * the table prefix comes from the pool the connection belongs to, and the
     * statement runs on this connection with nothing left to route.
     *
     * @param  string $table Table to update, optionally schema qualified
     * @return Update Builder for the statement
     */
    public function update(string $table): Update
    {
        return new Update(new FixedConnectionRoute($this), $this->grammar, $table);
    }

    /**
     * Start an INSERT statement over this connection.
     *
     * As with update(), the builder is handed this connection's grammar, so
     * the table prefix comes from the pool the connection belongs to, and the
     * statement runs on this connection with nothing left to route.
     *
     * @param  string $table Table to insert into, optionally schema qualified
     * @return Insert Builder for the statement
     */
    public function insert(string $table): Insert
    {
        return new Insert(new FixedConnectionRoute($this), $this->grammar, $table);
    }

    /**
     * Write many rows as several INSERT statements rather than one.
     *
     * A statement carrying every row of a large import is refused by the
     * server, and building it holds all of the rows in memory at once. This
     * sends one INSERT per $chunkSize rows and keeps only the current chunk,
     * so $rows may be a Generator reading a file a line at a time.
     *
     * What refuses the oversized statement is usually the number of
     * placeholders rather than `max_allowed_packet`: both servers cap a
     * prepared statement at 65,535 of them, which $chunkSize rows of a wide
     * table reach while the packet is still nearly empty. Measured on MySQL
     * 8.0.46 and MariaDB 10.11.18, both with the default $chunkSize: 65
     * columns went in and 66 answered 1390, with the packet limit at 64 MB and
     * 16 MB. A table wide enough for that wants a smaller $chunkSize.
     *
     * ```php
     * $written = $connection->insertChunked('users', $rowsFromCsv, chunkSize: 500);
     * ```
     *
     * Every row writes the same columns, as it does for a single INSERT: the
     * first row settles which they are and a later one naming a different set
     * is refused. Whether two rows land in the same chunk is a matter of
     * $chunkSize, so the check is made across the whole call rather than within
     * a chunk — otherwise the same rows would be accepted or refused depending
     * on a number chosen for how much to send at once.
     *
     * $atomicBatch says what a failure part way through leaves behind. True
     * wraps the whole call in one transaction, so a chunk that fails takes the
     * ones before it with it. False sends the chunks as they come and each is
     * committed on its own, which is what an import too large to hold open
     * wants; the rows written before the failure stay, and $onProgress is how
     * the caller knows where it stopped.
     *
     * Neither opens a transaction when this connection is already in one. The
     * rows then belong to that transaction and are committed or rolled back
     * with it, which means $atomicBatch = false does not commit per chunk
     * there. Nesting is not available (there are no savepoints), and taking
     * the caller's transaction over would be the more surprising of the two.
     *
     * $onProgress is called after each chunk is written, with the number of
     * rows written so far — the value this returns, once the last chunk is
     * done — and the index of the chunk, counting from 0. It is not called for
     * an empty $rows, which writes nothing and returns 0.
     *
     * @param  string                      $table       Table to insert into, optionally schema qualified
     * @param  iterable<array-key, mixed>  $rows        Rows, each a column-name-to-value array
     * @param  int                         $chunkSize   Rows per INSERT
     * @param  bool                        $atomicBatch Whether to wrap the whole call in one transaction
     * @param  Closure(int, int):void|null $onProgress  Called after each chunk with rows written so far and the chunk index
     * @return int                         Number of rows written
     * @throws InvalidArgumentException    When $chunkSize is below 1, an identifier is malformed, an element is not a row, a row names no column, or a row names different columns than the first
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
        if ($chunkSize < 1) {
            throw new InvalidArgumentException('chunkSize must be at least 1, got ' . $chunkSize . '.');
        }

        if ($atomicBatch && !$this->pdo->inTransaction()) {
            // A closure's captured variables can be dumped out of the trace, so the rows go in sealed.
            $sealed = new SensitiveParameterValue($rows);

            return $this->transaction(
                static fn (self $connection): int => $connection->writeChunks($table, $sealed->getValue(), $chunkSize, $onProgress),
            );
        }

        return $this->writeChunks($table, $rows, $chunkSize, $onProgress);
    }

    /**
     * Replace the grammar handed to the query builders this connection starts.
     *
     * ConnectionManager calls this with a grammar carrying the pool's table
     * prefix, which is why the builders never build a grammar themselves.
     * A Grammar subclass can change how the existing statements and clauses
     * are written, reading the values the builders hand it. Adding a kind of
     * statement is not something a replacement grammar can do.
     *
     * @param  Grammar $grammar Grammar to write the SQL of subsequent builders
     * @return void
     */
    public function setGrammar(Grammar $grammar): void
    {
        $this->grammar = $grammar;
    }

    /**
     * Quote a column name the way the builders of this connection do.
     *
     * For the statement a builder cannot express, where the SQL has to be
     * written out and a name in it comes from somewhere else. What comes back
     * carries the table prefix of this connection, so the name means the same
     * table the builders would reach, and goes into an Expression rather than
     * being compared against one: Expression::column() is what names a column
     * where a value would stand.
     *
     * Only the name is quoted. Everything else in the SQL an Expression
     * carries is still the caller's to get right.
     *
     * @param  string                   $identifier Column name, optionally qualified ('users.id')
     * @return string                   Backtick-quoted name, with the table prefix applied
     * @throws InvalidArgumentException When a segment is empty, the name has more than three segments, or `*` stands where it has no meaning
     */
    public function quoteIdentifier(string $identifier): string
    {
        return $this->grammar->quoteIdentifier($identifier);
    }

    /**
     * Quote a table name the way the builders of this connection do.
     *
     * The counterpart of quoteIdentifier() for a name that stands for a table
     * on its own, as in a CREATE TABLE written by hand. quoteIdentifier() reads
     * a lone name as a column, and a column takes no prefix, so the two answer
     * differently for the same word.
     *
     * @param  string                   $table Table name, optionally schema qualified ('reporting.users')
     * @return string                   Backtick-quoted name, with the table prefix applied
     * @throws InvalidArgumentException When a segment is empty or the name has more than two segments
     */
    public function quoteTable(string $table): string
    {
        return $this->grammar->quoteTable($table);
    }

    /**
     * Inject a PSR-3 logger and the per-connection logging options.
     *
     * Failure logging is unconditional once a logger is present. The options
     * gate slow-query / log-all-queries output and binding redaction.
     * Tests and callers that don't need query logging can leave the logger
     * unset; the connection then logs nothing.
     *
     * @internal Called by ConnectionManager when it opens the connection.
     *
     * @param  LoggerInterface $logger  PSR-3 logger (typically the `database` channel from LogManager)
     * @param  LoggingOptions  $options Logging behavior: bindings redaction, log-all-queries, slow threshold
     * @return void
     */
    public function setLogger(LoggerInterface $logger, LoggingOptions $options): void
    {
        $this->logger         = $logger;
        $this->loggingOptions = $options;
    }

    /**
     * Make query exceptions hold '[redacted]' in place of each bound value.
     *
     * Covers `QueryException::$bindings` only. The message, the chained
     * PDOException and its trace still carry what the server and PDO put there.
     *
     * @internal Called by ConnectionManager when it opens a connection for a pool whose `log_bindings` is false.
     *
     * @return void
     */
    public function redactExceptionBindings(): void
    {
        $this->redactsExceptionBindings = true;
    }

    /**
     * Say which other connections run on the same persistent server session as this one.
     *
     * @internal Called by ConnectionManager when it opens a persistent connection.
     *
     * @param  SharedSession $session Object every connection of that session is given
     * @return void
     */
    public function shareSession(SharedSession $session): void
    {
        $this->sharedSession = $session;
    }

    /**
     * Record that this connection is known to be of no further use.
     *
     * @internal Called by ConnectionManager when a health check finds the replica behind a held connection down.
     *
     * @return void
     */
    public function markLost(): void
    {
        $this->lost = true;
    }

    /**
     * Whether the connection is lost and no open transaction is left to wait for.
     *
     * A dropped connection still answers inTransaction() with true, also after
     * a rollback() that failed, so a commit() or rollback() that failed on a
     * lost connection counts as the end of its transaction. A transaction
     * closed by SQL alone on a lost connection cannot be told apart from one
     * still open.
     *
     * @internal Read by ConnectionManager to decide when to stop handing this connection out.
     *
     * @return bool
     */
    public function isLostAndFinished(): bool
    {
        return $this->lost && (!$this->pdo->inTransaction() || $this->transactionCloseFailed);
    }

    /**
     * Note a statement failure, and remember when it means the connection is lost.
     *
     * @param  DatabaseException $e Exception about to be thrown
     * @return DatabaseException The same exception
     */
    private function noteFailure(DatabaseException $e): DatabaseException
    {
        if (self::meansConnectionLost($e)) {
            $this->lost = true;
        }

        return $e;
    }

    /**
     * Whether a failure says the connection is no longer usable.
     *
     * @param  DatabaseException $e Failure of a statement
     * @return bool
     */
    private static function meansConnectionLost(DatabaseException $e): bool
    {
        return $e instanceof DatabaseConnectionException && !\in_array($e->driverCode, self::REFUSAL_ERROR_CODES, true);
    }

    /**
     * Note a failed COMMIT or ROLLBACK, which ends the wait for the transaction when it failed because the connection is lost.
     *
     * A COMMIT that fails for another reason, such as a deadlock, leaves the
     * transaction to the caller, also on a connection a probe has given up on.
     *
     * @param  DatabaseException $e Failure of the COMMIT or ROLLBACK
     * @return DatabaseException The same exception
     */
    private function noteCloseFailure(DatabaseException $e): DatabaseException
    {
        $this->noteFailure($e);
        $this->transactionCloseFailed = self::meansConnectionLost($e);

        return $e;
    }

    /**
     * Set how far fetched values are converted on this connection.
     *
     * ConnectionManager calls this with the pool's `casts` setting. Reading the
     * column types costs one call per column per statement, which is why Off
     * skips it entirely rather than converting nothing.
     *
     * @param  CastMode       $mode Preset to apply to statements that do not name one
     * @return void
     * @throws LogicException When the preset is Full and the bcmath extension is not loaded
     */
    public function setCastMode(CastMode $mode): void
    {
        if ($mode === CastMode::Full && !class_exists(Number::class)) {
            throw new LogicException('CastMode::Full needs the bcmath extension.');
        }

        $this->castMode = $mode;
    }

    /**
     * Set whether statements without a WHERE clause are refused on this connection.
     *
     * ConnectionManager calls this with the pool's `strict_mode` setting.
     *
     * @param  bool $strict Whether to refuse an unconditioned UPDATE or DELETE
     * @return void
     */
    public function setStrictMode(bool $strict): void
    {
        $this->strictMode = $strict;
    }

    /**
     * Whether this connection refuses an UPDATE or DELETE with no WHERE clause.
     *
     * Read by the query builders when a statement runs. It is a property of the
     * connection rather than of the statement, so where a builder ends up
     * decides whether the guard applies to it.
     *
     * @return bool
     */
    public function isStrictMode(): bool
    {
        return $this->strictMode;
    }

    /**
     * Set the name of the table that records which migrations have run.
     *
     * ConnectionManager calls this with the pool's `migrations_table` setting.
     *
     * @param  string $table Table name, before the table prefix is applied
     * @return void
     */
    public function setMigrationsTable(string $table): void
    {
        $this->migrationsTable = $table;
    }

    /**
     * Name of the table that records which migrations have run, before the table prefix.
     *
     * @return string
     */
    public function migrationsTable(): string
    {
        return $this->migrationsTable;
    }

    /**
     * Set the per-session query timeout in milliseconds (null disables it).
     *
     * Stored on the Connection but not issued to the server until the first
     * query() or statement() call: dialect detection (`SELECT VERSION()`)
     * has to run first to choose between MySQL `max_execution_time` and
     * MariaDB `max_statement_time`. Calling this resets the "applied" flag
     * so a fresh value will take effect on the next query — but a previously
     * applied value remains in effect on the server session until the next
     * SET SESSION fires (passing null does not retroactively clear it).
     *
     * Intended for one-time configuration before the first query runs.
     *
     * @param  int|null $ms Timeout in milliseconds (positive int) or null to disable
     * @return void
     */
    public function setQueryTimeoutMs(?int $ms): void
    {
        $this->queryTimeoutMs           = $ms;
        $this->queryTimeoutApplied      = false;
        $this->queryTimeoutResetPending = false;
    }

    /**
     * Set the session's query timeout back to the server's default before the first query.
     *
     * The reset is issued once, on the first query() or statement() call, like
     * a configured timeout. A later setQueryTimeoutMs() call cancels it, so a
     * timeout set there is issued instead, and null keeps its meaning of
     * issuing nothing.
     *
     * @internal Called by ConnectionManager when it opens a persistent connection for a pool that sets no timeout.
     *
     * @return void
     */
    public function resetQueryTimeoutOnFirstQuery(): void
    {
        $this->queryTimeoutResetPending = true;
        $this->queryTimeoutApplied      = false;
    }

    /**
     * Open a new Connection from a DSN, applying sloop's PDO defaults internally.
     *
     * Internally constructs a PDO with `ATTR_EMULATE_PREPARES=false`,
     * `ATTR_ERRMODE=EXCEPTION`, `ATTR_DEFAULT_FETCH_MODE=FETCH_ASSOC`, and
     * `ATTR_STRINGIFY_FETCHES=false`. Higher-level options (connect timeout,
     * init command, query timeout, etc.) are passed through `$options` —
     * caller-provided keys win over the sloop defaults. Tests and advanced
     * callers that need to inject a prepared PDO (custom driver, stubs, etc.)
     * use the constructor directly instead.
     *
     * @param  string                      $dsn            PDO DSN
     * @param  string|null                 $username       Database user
     * @param  string|null                 $password       Database password
     * @param  array<int, mixed>           $options        Extra or override PDO attributes
     * @param  string                      $connectionName Identifier for exception context and logs
     * @return self                        New Connection wrapping the freshly built PDO
     * @throws DatabaseConnectionException When the connection cannot be established
     */
    public static function open(
        string $dsn,
        ?string $username = null,
        #[SensitiveParameter]
        ?string $password = null,
        array $options = [],
        string $connectionName = '',
    ): self {
        $merged = $options + self::DEFAULT_PDO_OPTIONS;

        try {
            $pdo = new PDO($dsn, $username, $password, $merged);
        } catch (PDOException $e) {
            throw ExceptionFactory::fromPDOException($e, $connectionName);
        }

        return new self($pdo, $connectionName);
    }

    /**
     * Execute a SELECT-style statement and return the fetched rows.
     *
     * A timeout given here applies to this statement alone. How it is written
     * differs between the server flavors, so the statement is rewritten for
     * the one this connection reached; what that rewriting looks like, and
     * what the server does when the limit is hit, is in the database guide.
     *
     * @param  string                   $sql       SQL statement returning a result set
     * @param  array<int|string, mixed> $bindings  Parameters to bind
     * @param  int|null                 $timeoutMs Milliseconds this statement may run for, or null to leave it to the session
     * @param  CastMode|null            $casts     Conversion preset for this statement alone, or null to use the connection's
     * @return Result                   Fetched rows
     * @throws LogicException           When Full is asked for and the bcmath extension is not loaded
     * @throws InvalidArgumentException When the timeout is not positive, or the statement cannot carry one
     * @throws DatabaseException        When the statement fails, or one sent before it: the ROLLBACK that
     *                                  clears the session, dialect detection, or the SET SESSION for the
     *                                  query timeout
     * @throws UnexpectedValueException When PDO returns a row or a value outside what the drivers contract to
     *                                  return, when a conversion is asked for and the driver reports no column
     *                                  metadata, or when a value cannot be converted
     */
    public function query(
        string $sql,
        #[SensitiveParameter]
        array $bindings = [],
        ?int $timeoutMs = null,
        ?CastMode $casts = null,
    ): Result {
        if ($casts === CastMode::Full && !class_exists(Number::class)) {
            throw new LogicException('CastMode::Full needs the bcmath extension.');
        }

        $this->clearLeftoverSessionState();
        $this->applyQueryTimeoutIfPending();

        if ($timeoutMs !== null) {
            $sql = $this->withStatementTimeout($sql, $timeoutMs);
        }

        $startTime = $this->shouldMeasureElapsed() ? microtime(true) : null;

        try {
            $stmt  = $this->prepareAndExecute($sql, $bindings);
            $casts = $this->columnCasts($stmt, $casts ?? $this->castMode);
            $rows  = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!\is_array($row)) {
                    throw new UnexpectedValueException('PDO returned non-array row from FETCH_ASSOC');
                }
                $rows[] = $this->castRow(self::narrowRow($row), $casts);
            }
        } catch (DatabaseException $e) {
            $this->logQueryFailure($sql, $bindings, $e);

            throw $e;
        }

        if ($startTime !== null && $this->logger !== null) {
            $this->logQuerySuccess($this->logger, $sql, $bindings, $startTime, isSelect: true);
        }

        return new Result($rows);
    }

    /**
     * Narrow one fetched row to the value types the drivers return.
     *
     * PDO's own signature is too wide to analyse statically, and carrying that
     * width into Result would push the ambiguity into every caller's code. With
     * EMULATE_PREPARES and STRINGIFY_FETCHES both off, the supported drivers
     * return only these four value types, so anything else means the contract
     * this class relies on no longer holds and is worth failing on rather than
     * passing along.
     *
     * Column names stay array-key rather than string: a numeric column name
     * such as the one `SELECT 1` produces arrives as the string "1", and PHP
     * casts numeric string keys to int on assignment. Declaring string here
     * would be a claim the language cannot honour.
     *
     * @param  array<array-key, mixed>                 $row Row as returned by PDO under FETCH_ASSOC
     * @return array<array-key, int|float|string|null> The same row, narrowed
     * @throws UnexpectedValueException                When a value falls outside the driver contract
     */
    private static function narrowRow(array $row): array
    {
        $narrowed = [];

        foreach ($row as $column => $value) {
            if ($value !== null && !\is_int($value) && !\is_float($value) && !\is_string($value)) {
                throw new UnexpectedValueException(
                    'PDO returned an unsupported value type for column "'
                        . $column . '": ' . get_debug_type($value),
                );
            }

            $narrowed[$column] = $value;
        }

        return $narrowed;
    }

    /**
     * Work out which of a statement's columns are converted, and into what.
     *
     * Columns are read left to right and keyed by name, which is the direction
     * FETCH_ASSOC resolves two columns sharing a label in: the rightmost wins
     * in both, so the conversion follows the value it is applied to.
     *
     * @param  PDOStatement                 $stmt Executed statement to read the column types of
     * @param  CastMode                     $mode Preset deciding which columns qualify
     * @return array<array-key, ColumnCast> Conversion by column name; empty when nothing is converted
     * @throws UnexpectedValueException     When the driver reports no metadata for a column
     */
    private function columnCasts(PDOStatement $stmt, CastMode $mode): array
    {
        if ($mode === CastMode::Off) {
            return [];
        }

        $casts = [];
        $count = $stmt->columnCount();

        for ($index = 0; $index < $count; $index++) {
            $meta = $stmt->getColumnMeta($index);
            if ($meta === false) {
                throw new UnexpectedValueException(
                    'Connection [' . $this->connectionName . ']: the driver reports no metadata for column '
                        . $index . ', so casts cannot be applied. Set the pool\'s "casts" to CastMode::Off '
                        . 'to read this statement.',
                );
            }

            $name = $meta['name'];
            $cast = self::castForColumn($meta, $mode);

            // The rightmost decision replaces the earlier one, and that
            // includes deciding to leave the column alone: skipping the
            // assignment instead would leave the earlier column's conversion
            // pointed at a value it was not read from.
            if ($cast === null) {
                unset($casts[$name]);

                continue;
            }

            $casts[$name] = $cast;
        }

        return $casts;
    }

    /**
     * Decide what one column's values become under a preset.
     *
     * A column type the preset says nothing about returns null and keeps the
     * type the driver gave it. A driver that reports no native type for a
     * column is treated the same way: there is nothing to decide on.
     *
     * @param  array{native_type?: string, len: int} $meta One column's metadata from PDOStatement::getColumnMeta()
     * @param  CastMode                              $mode Preset deciding which column types qualify
     * @return ColumnCast|null                       Conversion for this column, or null to leave it alone
     */
    private static function castForColumn(array $meta, CastMode $mode): ?ColumnCast
    {
        $nativeType = $meta['native_type'] ?? null;
        if ($nativeType === null) {
            return null;
        }

        if ($nativeType === 'DATE' || $nativeType === 'DATETIME' || $nativeType === 'TIMESTAMP') {
            return ColumnCast::Datetime;
        }

        // TINYINT(1) is how a flag is stored; wider TINYINTs are small numbers.
        if ($mode !== CastMode::Datetime && $nativeType === 'TINY' && $meta['len'] === 1) {
            return ColumnCast::Boolean;
        }

        if ($mode === CastMode::Full && $nativeType === 'NEWDECIMAL') {
            return ColumnCast::Decimal;
        }

        return null;
    }

    /**
     * Apply the conversions to one narrowed row.
     *
     * @param  array<array-key, int|float|string|null>                               $row   Row as the driver returned it
     * @param  array<array-key, ColumnCast>                                          $casts Conversion by column name
     * @return array<array-key, int|float|string|bool|DateTimeImmutable|Number|null> The row with the converted columns replaced
     * @throws UnexpectedValueException                                              When a value cannot be converted
     */
    private function castRow(array $row, array $casts): array
    {
        if ($casts === []) {
            return $row;
        }

        $cast = [];

        foreach ($row as $column => $value) {
            $cast[$column] = isset($casts[$column])
                ? $this->castValue($column, $value, $casts[$column])
                : $value;
        }

        return $cast;
    }

    /**
     * Convert one value, leaving null as null.
     *
     * A null column has nothing to convert and stays null under every preset,
     * so a nullable date reads as `DateTimeImmutable|null` rather than needing
     * a sentinel.
     *
     * @param  int|string                         $column Column name, for the message when this fails
     * @param  int|float|string|null              $value  Value as the driver returned it
     * @param  ColumnCast                         $cast   Conversion to apply
     * @return bool|DateTimeImmutable|Number|null The converted value
     * @throws UnexpectedValueException           When the value cannot be converted
     */
    private function castValue(int|string $column, int|float|string|null $value, ColumnCast $cast): bool|DateTimeImmutable|Number|null
    {
        if ($value === null) {
            return null;
        }

        return match ($cast) {
            ColumnCast::Datetime => $this->toDateTime($column, (string) $value),
            ColumnCast::Boolean  => (bool) $value,
            ColumnCast::Decimal  => $this->toNumber($column, (string) $value),
        };
    }

    /**
     * Read one decimal as an exact number.
     *
     * @param  int|string               $column Column name, for the message when this fails
     * @param  string                   $value  Value as the driver returned it
     * @return Number                   The same value, keeping its scale
     * @throws UnexpectedValueException When the value is not written as a number
     */
    private function toNumber(int|string $column, string $value): Number
    {
        $unreadable = 'Connection [' . $this->connectionName . ']: column "' . $column . '" holds a value that is not a number, so it cannot be read as BcMath\\Number.';
        if (!is_numeric($value)) {
            throw new UnexpectedValueException($unreadable);
        }

        try {
            return new Number($value);
        } catch (ValueError $e) {
            // is_numeric() accepts forms BcMath\Number refuses, such as '1e5'.
            throw new UnexpectedValueException($unreadable, previous: $e);
        }
    }

    /**
     * WITH clause leading a statement, up to where the statement it leads begins.
     *
     * Each definition is a name, an optional column list and a body, and a
     * body is read as a balanced run of parentheses. A parenthesis inside a
     * quoted name, a string literal or a comment is not counted, so it cannot
     * end a body early and leave the rest of the definition to be read as the
     * statement. A comment matters most: the hint written after a parenthesis
     * a comment closed would land inside that comment and limit nothing.
     *
     * @var string
     */
    private const string WITH_CLAUSE = <<<'REGEX'
        ~\A WITH \s+ (?: RECURSIVE \s+ )?
            (?&definition) (?: \s* , \s* (?&definition) )* \s*
            (?(DEFINE)
                (?<definition> (?&name) \s* (?: (?&group) \s* )? AS \s* (?&group) )
                (?<name> `(?:[^`]|``)++` | [A-Za-z0-9_$]++ )
                (?<group> \( (?: [^()`'"\#/-]++ | `(?:[^`]|``)*+` | '(?:[^'\\]|\\.|'')*+' | "(?:[^"\\]|\\.|"")*+"
                    | \#[^\n]*+ | --(?=\s)[^\n]*+ | /\*(?:[^*]|\*(?!/))*+\*/ | [\#/-] | (?&group) )*+ \) )
            )
        ~xs
        REGEX;

    /**
     * The shape both servers write a DATE, DATETIME or TIMESTAMP in.
     *
     * Anchored at both ends. Matching a shape rather than rejecting a list of
     * bad values is what keeps this from being a losing game: the parser reads
     * some non-values as the current time (the empty string, a lone space, a
     * non-breaking space) and refuses others (a form feed, an ideographic
     * space), and which is which is not something to encode here.
     *
     * The fraction is capped at six digits because that is the widest a column
     * can declare, and both servers pad or round to the declared width rather
     * than handing back more.
     */
    private const string DATE_SHAPE = '/\A\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?)?\z/';

    /**
     * Read one date column's value, failing on anything PHP would guess at.
     *
     * Two things are checked, because either alone lets bad data through as a
     * real timestamp. The shape catches what is not a date at all, including
     * the values the parser silently reads as the current time. What the parser
     * itself reports catches the rest: it throws on a month past 12 or an hour
     * past 23, and warns on a zero date, which it reads as -0001-11-30, and on
     * a day past the end of its month, which it rolls into the next one.
     *
     * @param  int|string               $column Column name, for the message when this fails
     * @param  string                   $value  Value as the driver returned it
     * @return DateTimeImmutable        The parsed value
     * @throws UnexpectedValueException When the value is not a date PHP reads unambiguously, or when the
     *                                  pattern that checks the shape could not run
     */
    private function toDateTime(int|string $column, string $value): DateTimeImmutable
    {
        $shaped = preg_match(self::DATE_SHAPE, $value);
        if ($shaped === false) {
            // Separate from a value that does not match: the pattern did not
            // run at all. PCRE gives up on its own resource limits, and saying
            // the value is not a date would send the reader after the data
            // instead of after the limit that stopped the check.
            throw new UnexpectedValueException(
                'Connection [' . $this->connectionName . ']: the check for date columns could not run ('
                    . preg_last_error_msg() . '), so column "' . $column . '" was left unread.',
            );
        }

        if ($shaped === 0) {
            throw $this->unreadableDate($column, $value);
        }

        try {
            $parsed = new DateTimeImmutable($value);
        } catch (DateMalformedStringException $e) {
            throw $this->unreadableDate($column, $value, $e);
        }

        // Reaching here means the value parsed, and a parse that produced an
        // error threw instead, so what is left to find is a warning: the zero
        // date read as -0001-11-30, or a day rolled into the next month. The
        // counts are not read separately because false is already the answer
        // for a value the parser had nothing to say about.
        if (DateTimeImmutable::getLastErrors() !== false) {
            throw $this->unreadableDate($column, $value);
        }

        return $parsed;
    }

    /**
     * Build the failure for a date column whose value cannot be read.
     *
     * The value itself goes into the message, where narrowRow() reports only
     * the type. The two say different things: there the value is the right
     * shape and the wrong type, so naming the type is the whole answer, while
     * here the value is what is wrong and the only thing to go on. What can
     * reach this point is narrow — the servers write a date or a zero date
     * into a date column whatever is handed to them, and an expression that
     * mixes a date with something else comes back typed as a string, which is
     * not converted at all.
     *
     * @param  int|string               $column   Column the value came from
     * @param  string                   $value    Value as the driver returned it
     * @param  Throwable|null           $previous Parser failure, when there was one
     * @return UnexpectedValueException The failure to throw
     */
    private function unreadableDate(int|string $column, string $value, ?Throwable $previous = null): UnexpectedValueException
    {
        return new UnexpectedValueException(
            'Connection [' . $this->connectionName . ']: column "' . $column . '" holds "' . $value
                . '", which is not a date PHP can read.',
            0,
            $previous,
        );
    }

    /**
     * Execute a DML/DDL statement and return the number of affected rows.
     *
     * DDL statements return 0 — MySQL/MariaDB do not report affected rows
     * for schema changes.
     *
     * @param  string                   $sql      SQL statement
     * @param  array<int|string, mixed> $bindings Parameters to bind
     * @return int                      Number of affected rows
     * @throws DatabaseException        When the statement fails, or one sent before it: the ROLLBACK that
     *                                  clears the session, dialect detection, or the SET SESSION for the
     *                                  query timeout
     */
    public function statement(string $sql, #[SensitiveParameter] array $bindings = []): int
    {
        $this->clearLeftoverSessionState();
        $this->applyQueryTimeoutIfPending();

        $startTime = $this->shouldMeasureElapsed() ? microtime(true) : null;

        try {
            $stmt = $this->prepareAndExecute($sql, $bindings);
        } catch (DatabaseException $e) {
            $this->logQueryFailure($sql, $bindings, $e);

            throw $e;
        }

        if ($startTime !== null && $this->logger !== null) {
            $this->logQuerySuccess($this->logger, $sql, $bindings, $startTime, isSelect: false);
        }

        return $stmt->rowCount();
    }

    /**
     * The id this connection's last INSERT gave the first row it wrote.
     *
     * It belongs to the connection rather than to the server, so it answers for
     * the statements run over this connection alone. A statement that wrote no
     * row with an AUTO_INCREMENT column leaves it at 0.
     *
     * A persistent connection carries the value over from the request that
     * used it before, which is why it is read straight after the INSERT that
     * set it rather than kept for later.
     *
     * A driver with no id to give answers `'0'`, which comes back as 0. A
     * driver that does not support the call at all reports SQLSTATE IM001,
     * which under this framework's ERRMODE_EXCEPTION is an exception rather
     * than a value.
     *
     * An id that fits a PHP int comes back as one. A BIGINT UNSIGNED column
     * counts past what a PHP int holds, so an id beyond that comes back as its
     * digits in a string. Code that reads the id either accepts both types or
     * writes it somewhere that takes a string.
     *
     * @return int|string Id of the last inserted row as an int, its digits as a string when it does not fit one, or 0 when there is none to report
     */
    public function lastInsertId(): int|string
    {
        $id = $this->pdo->lastInsertId();

        if ($id === false) {
            return 0;
        }

        return $id === (string) (int) $id ? (int) $id : $id;
    }

    /**
     * Write a value the way SQL spells it, so a statement can be shown with its values in place.
     *
     * This is for reading a statement, not for building one. Text assembled
     * this way never reaches the server: the values a statement runs with are
     * bound, and binding is the boundary that keeps a value from being read as
     * SQL. Strings are handed to the driver rather than quoted here, so the
     * rendering follows the connection's own rules.
     *
     * Everything but null is written as a quoted string, because that is what
     * the server receives: bindings are passed to PDOStatement::execute() as
     * an array, which binds every one of them as a string. Writing a number
     * bare would describe a statement that can select different rows than the
     * one that ran — `code = 5` compares numerically and matches a stored
     * '5.0', while the `code = '5'` that actually runs does not.
     *
     * @param  string|int|float|bool|null $value Value to write out
     * @return string                     The value as SQL text
     * @throws RuntimeException           When the driver declines to quote a string
     *
     * @internal Rendering for Query::toRawSql().
     */
    public function quoteLiteral(string|int|float|bool|null $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        // A cast spells a value the way PDO does when it binds it as a string,
        // which is the whole point here: a bool becomes '1' or the empty
        // string, and a float follows the precision ini setting exactly as the
        // driver's own conversion does. That is not the shortest text the float
        // reads back from — var_export writes that one, and 0.1 + 0.2 shows the
        // difference — but what the server receives is what this has to show.
        // NAN is the single value a cast has no spelling for, and warns on.
        $text = \is_float($value) && is_nan($value)
            ? var_export($value, true)
            : (string) $value;

        $quoted = $this->pdo->quote($text);

        if ($quoted === false) {
            throw new RuntimeException(
                'The database driver does not support quoting a string, so the statement cannot be shown with its values in place.',
            );
        }

        return $quoted;
    }

    /**
     * Begin a transaction, optionally applying an isolation level.
     *
     * MySQL/MariaDB's `SET TRANSACTION` applies only to the next single
     * transaction, so the session returns to the server default after
     * commit/rollback. Nested transactions are not supported.
     *
     * A level that was sent stays pending in the session until a transaction
     * takes it, so a BEGIN that fails is followed by a ROLLBACK to drop it.
     *
     * @param  IsolationLevel    $level Isolation level (Default leaves the server default)
     * @return void
     * @throws LogicException    When another transaction is already active
     * @throws DatabaseException When the server rejects BEGIN or SET TRANSACTION, or the
     *                           ROLLBACK that clears the session before them
     */
    public function begin(IsolationLevel $level = IsolationLevel::Default): void
    {
        if ($this->pdo->inTransaction()) {
            throw new LogicException('Cannot begin a transaction while another is active (nesting is not supported).');
        }

        $this->transactionCloseFailed = false;
        $this->clearLeftoverSessionState();

        $setTransaction = $level->toSqlStatement();
        if ($setTransaction !== '') {
            $this->execSimple($setTransaction);
        }

        try {
            $this->pdo->beginTransaction();
        } catch (PDOException $e) {
            if ($setTransaction !== '') {
                $this->discardPendingLevel();
            }

            throw $this->noteFailure($this->classifyFailure($e, 'BEGIN'));
        }
    }

    /**
     * Commit the active transaction.
     *
     * @return void
     * @throws LogicException    When no transaction is active
     * @throws DatabaseException When COMMIT fails
     */
    public function commit(): void
    {
        if (!$this->pdo->inTransaction()) {
            throw new LogicException('Cannot commit: no active transaction.');
        }

        try {
            $this->pdo->commit();
        } catch (PDOException $e) {
            throw $this->noteCloseFailure($this->classifyFailure($e, 'COMMIT'));
        }
    }

    /**
     * Roll back the active transaction.
     *
     * @return void
     * @throws LogicException    When no transaction is active
     * @throws DatabaseException When ROLLBACK fails
     */
    public function rollback(): void
    {
        if (!$this->pdo->inTransaction()) {
            throw new LogicException('Cannot rollback: no active transaction.');
        }

        try {
            $this->pdo->rollBack();
        } catch (PDOException $e) {
            throw $this->noteCloseFailure($this->classifyFailure($e, 'ROLLBACK'));
        }
    }

    /**
     * Report whether this connection is inside an active transaction.
     *
     * @return bool
     */
    public function inTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }

    /**
     * Run $callback inside a transaction, rolling back on exception.
     *
     * When $callback (or the commit itself) throws DeadlockException or
     * LockWaitTimeoutException, the transaction is retried up to $maxAttempts
     * times with $backoffMs milliseconds of linear sleep between attempts.
     * Any other exception is re-thrown immediately after rollback.
     *
     * @template TReturn
     * @param  Closure(self): TReturn   $callback    Receives this Connection
     * @param  IsolationLevel           $level       Isolation level for each attempt
     * @param  int                      $maxAttempts Maximum attempts (1 = no retry)
     * @param  int                      $backoffMs   Milliseconds between retries
     * @return TReturn                  Return value from the successful attempt
     * @throws InvalidArgumentException When $maxAttempts is below 1 or $backoffMs is negative
     * @throws LogicException           When already in a transaction
     * @throws DatabaseException        When begin/commit fails or retries are exhausted
     *
     * @param-immediately-invoked-callable $callback
     *
     * @noinspection PhpDocMissingThrowsInspection — callback-thrown exceptions rethrown unchanged per coding-standards
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function transaction(
        Closure $callback,
        IsolationLevel $level = IsolationLevel::Default,
        int $maxAttempts = 1,
        int $backoffMs = 0,
    ): mixed {
        if ($maxAttempts < 1) {
            throw new InvalidArgumentException('maxAttempts must be at least 1, got ' . $maxAttempts . '.');
        }

        if ($backoffMs < 0) {
            throw new InvalidArgumentException('backoffMs must not be negative, got ' . $backoffMs . '.');
        }

        if ($this->pdo->inTransaction()) {
            throw new LogicException('Cannot start a nested transaction (savepoints are not supported).');
        }

        for ($attempt = 1;; $attempt++) {
            $this->begin($level);

            try {
                $result = $callback($this);
                $this->pdo->commit();

                return $result;
            } catch (Throwable $e) {
                $thrown = $this->rollbackAndNormalize($e);

                // A failed rollback can leave the PDO transaction open; retrying
                // would then hit begin()'s nested-transaction guard and mask the
                // original exception with a LogicException. Surface the original.
                if ($this->shouldRetry($thrown, $attempt, $maxAttempts) && !$this->pdo->inTransaction()) {
                    $this->sleepBackoff($backoffMs);

                    continue;
                }

                throw $thrown;
            }
        }
    }

    /**
     * Wrap a failure of a statement on this connection in the sloop exception for it.
     *
     * The server is read from what the handle learnt when it connected, so
     * nothing is sent to a connection that may already be gone. A handle that
     * does not report a version leaves the server unknown.
     *
     * @param  PDOException             $e        Failure the driver raised
     * @param  string                   $sql      Statement that failed
     * @param  array<int|string, mixed> $bindings Values bound to the statement
     * @return DatabaseException        Exception that describes the failure
     */
    private function classifyFailure(
        PDOException $e,
        string $sql = '',
        #[SensitiveParameter]
        array $bindings = [],
    ): DatabaseException {
        $version = $this->pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        $dialect = \is_string($version) ? Dialect::detect($version) : null;

        return ExceptionFactory::fromPDOException($e, $this->connectionName, $sql, $bindings, $dialect);
    }

    /**
     * Detected server dialect (MySQL or MariaDB).
     *
     * Cached after the first call.
     *
     * @return Dialect
     * @throws DatabaseException When `SELECT VERSION()` fails
     */
    public function dialect(): Dialect
    {
        return $this->dialect ??= Dialect::detect($this->serverVersion());
    }

    /**
     * Raw `SELECT VERSION()` output.
     *
     * Cached after the first call.
     *
     * @return string
     * @throws DatabaseException When `SELECT VERSION()` fails
     */
    public function serverVersion(): string
    {
        return $this->serverVersion ??= $this->probeServerVersion();
    }

    /**
     * Send a `DO 1` ping to confirm the underlying connection is still alive.
     *
     * Issued via `PDO::exec()` so the round-trip skips prepared-statement
     * setup; cost-wise comparable to MySQL's `COM_PING`. Detects connections
     * the server has silently closed (e.g. `wait_timeout`) before the next
     * real query would. Used by ConnectionManager's replica health check
     * after a successful PDO connect.
     *
     * @return void
     * @throws DatabaseException When the ping query fails
     */
    public function ping(): void
    {
        $this->execSimple('DO 1');
    }

    /**
     * Send the rows one INSERT per chunk, counting what went in.
     *
     * The buffer holds at most one chunk, so a Generator handed to
     * insertChunked() is read a chunk at a time rather than drawn out in full.
     *
     * @param  string                      $table      Table to insert into
     * @param  iterable<array-key, mixed>  $rows       Rows, each a column-name-to-value array
     * @param  int                         $chunkSize  Rows per INSERT, at least 1
     * @param  Closure(int, int):void|null $onProgress Called after each chunk with rows written so far and the chunk index
     * @return int                         Number of rows written
     * @throws InvalidArgumentException    When an identifier is malformed, an element is not a row, a row names no column, or a row names different columns than the first
     * @throws DatabaseException           When a statement fails
     */
    private function writeChunks(
        string $table,
        #[SensitiveParameter]
        iterable $rows,
        int $chunkSize,
        ?Closure $onProgress,
    ): int {
        $buffer     = [];
        $columns    = null;
        $written    = 0;
        $chunkIndex = 0;
        $index      = 0;

        foreach ($rows as $row) {
            $columns  = $this->requireSameColumns($row, $columns, $index);
            $buffer[] = $row;
            $index++;

            if (\count($buffer) < $chunkSize) {
                continue;
            }

            $written += $this->writeChunk($table, $buffer);
            $onProgress?->__invoke($written, $chunkIndex);

            $buffer = [];
            $chunkIndex++;
        }

        if ($buffer !== []) {
            $written += $this->writeChunk($table, $buffer);
            $onProgress?->__invoke($written, $chunkIndex);
        }

        return $written;
    }

    /**
     * Write one chunk as a single INSERT and report how many rows it wrote.
     *
     * @param  string                   $chunkTable Table to insert into
     * @param  list<mixed>              $chunk      Rows of this chunk, never empty
     * @return int                      Number of rows written
     * @throws InvalidArgumentException When an identifier is malformed, an element is not a row, a row names no column, or a row names different columns than the first of the chunk
     * @throws DatabaseException        When the statement fails, or one statement() sends before it
     */
    private function writeChunk(string $chunkTable, #[SensitiveParameter] array $chunk): int
    {
        $compiled = $this->insert($chunkTable)->values($chunk)->compile();

        return $this->statement($compiled->sql, $compiled->bindings);
    }

    /**
     * Check one row against the columns already settled, or settle them from it.
     *
     * Every row is checked here rather than only the first of each chunk, so
     * that the index a message names counts from the start of the call rather
     * than from the start of whichever chunk the row fell into. What is
     * checked is the shape of the row: that it is an array, and that it names
     * the columns the first row named. The values it carries are left to
     * Insert::values(), and a message about one of those counts from the start
     * of its chunk.
     *
     * @param  mixed                    $row     Row to check
     * @param  list<array-key>|null     $columns Columns settled by the first row of the call, or null before it
     * @param  int                      $index   Position of the row among all the rows given, to name in a message
     * @return list<array-key>          The settled columns, taken from this row where there were none
     * @throws InvalidArgumentException When the row is not an array, or names different columns than the first
     */
    private function requireSameColumns(mixed $row, ?array $columns, int $index): array
    {
        if (!\is_array($row)) {
            throw new InvalidArgumentException(
                'insertChunked() writes a row per element, so each element must be an array, got '
                . get_debug_type($row) . ' at index ' . $index . '.',
            );
        }

        $keys = array_keys($row);

        if ($columns === null) {
            return $keys;
        }

        if ($keys !== $columns) {
            throw new InvalidArgumentException(
                'Every row of insertChunked() writes the same columns, since a chunk is one INSERT and the chunks'
                . ' are split by count rather than by what the rows name. The first row names '
                . self::describeColumns($columns) . ' and the row at index ' . $index . ' names '
                . self::describeColumns($keys) . '.',
            );
        }

        return $columns;
    }

    /**
     * Name a set of columns the way a message reads them.
     *
     * @param  list<array-key> $columns Column names in the order they were given
     * @return string          The names quoted and joined, or a word for none
     */
    private static function describeColumns(array $columns): string
    {
        return $columns === [] ? 'no column' : '"' . implode('", "', $columns) . '"';
    }

    /**
     * Roll back silently (if still in a transaction) and normalize $e to a sloop exception.
     *
     * Rollback failures are logged at `warning` level (never thrown) because the
     * caller still needs the original exception. Rollback failure usually signals
     * connection drop or protocol breakage, so visibility matters even though
     * we do not surface it directly.
     *
     * @param  Throwable $e Exception that aborted the transaction body
     * @return Throwable Normalized exception (PDOException wrapped, others unchanged)
     */
    private function rollbackAndNormalize(Throwable $e): Throwable
    {
        $normalized = $e instanceof PDOException
            ? $this->noteFailure($this->classifyFailure($e))
            : $e;

        if ($this->pdo->inTransaction()) {
            try {
                $this->pdo->rollBack();
            } catch (PDOException $rollbackError) {
                $this->noteCloseFailure($this->classifyFailure($rollbackError, 'ROLLBACK'));
                $this->logger?->warning(
                    'rollback failed during exception unwind',
                    [
                        'rollback_error'     => $rollbackError->getMessage(),
                        'original_exception' => $e::class,
                        'original_message'   => $e->getMessage(),
                        'connection_name'    => $this->connectionName,
                    ],
                );
            }
        }

        return $normalized;
    }

    /**
     * Decide whether the failed attempt should be retried.
     *
     * @param  Throwable $e           Normalized exception from the failed attempt
     * @param  int       $attempt     1-based index of the attempt that failed
     * @param  int       $maxAttempts Maximum attempts allowed
     * @return bool      True if a retry is warranted and allowed
     */
    private function shouldRetry(Throwable $e, int $attempt, int $maxAttempts): bool
    {
        if ($attempt >= $maxAttempts) {
            return false;
        }

        return $e instanceof DeadlockException || $e instanceof LockWaitTimeoutException;
    }

    /**
     * Sleep between retries.
     *
     * @param  int  $backoffMs Milliseconds to sleep (0 or less means no sleep)
     * @return void
     */
    private function sleepBackoff(int $backoffMs): void
    {
        if ($backoffMs > 0) {
            usleep($backoffMs * 1000);
        }
    }

    /**
     * Probe the server version via `SELECT VERSION()`; called lazily by serverVersion().
     *
     * @return string            Raw `SELECT VERSION()` output, or '' if the driver returned false instead of throwing
     * @throws DatabaseException When `SELECT VERSION()` fails
     */
    private function probeServerVersion(): string
    {
        try {
            $statement = $this->pdo->query('SELECT VERSION()');
        } catch (PDOException $e) {
            throw $this->noteFailure($this->classifyFailure($e, 'SELECT VERSION()'));
        }

        // Defensive: unreachable under ERRMODE_EXCEPTION (contractual for open()),
        // but tolerate callers that inject a PDO with a different error mode.
        return $statement === false ? '' : (string) $statement->fetchColumn();
    }

    /**
     * Execute a simple non-result SQL statement with no bindings.
     *
     * @param  string            $sql SQL to execute
     * @return void
     * @throws DatabaseException When the statement fails
     */
    private function execSimple(string $sql): void
    {
        try {
            $this->pdo->exec($sql);
        } catch (PDOException $e) {
            throw $this->noteFailure($this->classifyFailure($e, $sql));
        }
    }

    /**
     * Drop a pending level before the next statement: an earlier use of a persistent session left it, or a failed BEGIN.
     *
     * A request that ends between SET TRANSACTION and BEGIN, on a fatal error
     * for one, leaves the isolation level to whatever the session runs next.
     * A session in a transaction is left alone: persistent handles are shared,
     * so the transaction may be another Connection's.
     *
     * When another connection of the same session has failed to drop a level
     * and none has since, this one drops it too, however often it has
     * cleared the session before.
     *
     * @return void
     * @throws DatabaseException When the ROLLBACK fails
     */
    private function clearLeftoverSessionState(): void
    {
        $sharedLevelPending = $this->sharedSession?->levelNotDropped === true;

        if ($this->leftoverStateCleared && !$sharedLevelPending) {
            return;
        }

        if (!$this->pendingLevelNotDropped && !$sharedLevelPending && $this->pdo->getAttribute(PDO::ATTR_PERSISTENT) !== true) {
            $this->leftoverStateCleared = true;

            return;
        }

        if ($this->pdo->inTransaction()) {
            return;
        }

        try {
            $this->execSimple(self::DISCARD_SQL);
        } catch (DatabaseException $e) {
            $this->logSessionFailure('failed to clear the session: ', $e);

            throw $e;
        }

        $this->leftoverStateCleared = true;

        if ($this->sharedSession !== null) {
            $this->sharedSession->levelNotDropped = false;
        }
    }

    /**
     * Drop the isolation level a failed BEGIN left pending.
     *
     * A failure here is logged and not thrown, so that the caller gets the
     * BEGIN failure that led to it. This Connection then clears the session
     * again before its next statement, and until one of them has dropped the
     * level, so does any other Connection given the same SharedSession.
     *
     * @return void
     */
    private function discardPendingLevel(): void
    {
        try {
            $this->execSimple(self::DISCARD_SQL);
        } catch (DatabaseException $e) {
            $this->logSessionFailure('failed to drop the pending isolation level: ', $e);
            $this->leftoverStateCleared   = false;
            $this->pendingLevelNotDropped = true;

            if ($this->sharedSession !== null) {
                $this->sharedSession->levelNotDropped = true;
            }
        }
    }

    /**
     * Log a failure to put the session into the expected state.
     *
     * @param  string            $prefix What could not be done, ending in a separator
     * @param  DatabaseException $e      Failure from the server
     * @return void
     */
    private function logSessionFailure(string $prefix, DatabaseException $e): void
    {
        $this->logger?->error(
            $prefix . $e->getMessage(),
            [
                'sqlstate'        => $e->sqlState,
                'driver_code'     => $e->driverCode,
                'connection_name' => $this->connectionName,
            ],
        );
    }

    /**
     * Issue the configured per-session query timeout to the server on the first call.
     *
     * The timeout statement differs between server flavors (MySQL uses
     * `max_execution_time` in milliseconds and applies only to SELECT;
     * MariaDB uses `max_statement_time` in fractional seconds and applies
     * to every statement), so dialect detection has to run before the
     * SET SESSION can be assembled. The result is cached in
     * $queryTimeoutApplied so subsequent queries do not re-issue it.
     *
     * With no timeout set and resetQueryTimeoutOnFirstQuery() called, the
     * same variable is set to DEFAULT instead, which takes the server's global
     * value.
     *
     * Failures here are logged at `error` level when a logger is present
     * and then re-thrown so the caller learns the timeout was not applied.
     *
     * @return void
     * @throws DatabaseException When dialect detection or the SET SESSION fails
     */
    private function applyQueryTimeoutIfPending(): void
    {
        if ($this->queryTimeoutApplied || ($this->queryTimeoutMs === null && !$this->queryTimeoutResetPending)) {
            return;
        }

        try {
            $ms  = $this->queryTimeoutMs;
            $sql = match ($this->dialect()) {
                Dialect::MySQL   => 'SET SESSION max_execution_time = ' . ($ms ?? 'DEFAULT'),
                Dialect::MariaDB => 'SET SESSION max_statement_time = ' . ($ms === null ? 'DEFAULT' : \sprintf('%.3F', $ms / 1000)),
            };
            $this->execSimple($sql);
            $this->queryTimeoutApplied = true;
        } catch (DatabaseException $e) {
            $this->logSessionFailure('failed to apply query timeout: ', $e);

            throw $e;
        }
    }

    /**
     * Rewrite a SELECT so the server gives up on it after the given time.
     *
     * MySQL takes the limit as an optimizer hint written into the select list
     * and counts in milliseconds; MariaDB takes it as a prefix that scopes a
     * SET to one statement and counts in seconds. Neither form is understood
     * by the other server, so which one is written depends on the dialect this
     * connection detected.
     *
     * Both forms attach to a statement that opens with SELECT, which is what
     * makes the demand for that opening a property of the rewriting rather
     * than a rule about which statements deserve a limit. Anything else is
     * refused here instead of on the server, so the same code is refused on
     * both flavors rather than on whichever one cannot parse the result.
     *
     * A combined statement opens with its first SELECT inside a parenthesis,
     * and takes the limit there as well: on both servers it cuts short a
     * statement whose slow part is in a later SELECT.
     *
     * A statement opening with a WITH clause takes the limit on the SELECT
     * that follows the clause. MySQL ignores the hint written inside one of
     * the clause's definitions, and applies it to the whole statement,
     * definitions included, when it is written on that SELECT. MariaDB's
     * prefix scopes the whole statement either way.
     *
     * @param  string                   $sql       SQL of the statement to limit
     * @param  int                      $timeoutMs Milliseconds the statement may run for
     * @return string                   The statement carrying the limit
     * @throws InvalidArgumentException When the timeout is not positive, the statement does not open with SELECT, alone or after a WITH clause, or its WITH clause cannot be read
     * @throws DatabaseException        When dialect detection fails
     */
    private function withStatementTimeout(string $sql, int $timeoutMs): string
    {
        if ($timeoutMs < 1) {
            throw new InvalidArgumentException(
                'A statement timeout is a count of milliseconds to run for, so it starts at 1; got ' . $timeoutMs . '.',
            );
        }

        $matched = preg_match(self::WITH_CLAUSE, $sql, $clause);

        if ($matched === false) {
            throw new InvalidArgumentException(
                'A statement timeout could not be written: the WITH clause leading the statement is too large or nested'
                . ' too deeply to find the SELECT after it.',
            );
        }

        $at        = $matched === 1 ? \strlen($clause[0]) : 0;
        $statement = substr($sql, $at);

        $opening = match (true) {
            str_starts_with($statement, 'SELECT ')  => 'SELECT ',
            str_starts_with($statement, '(SELECT ') => '(SELECT ',
            default                                 => throw new InvalidArgumentException(
                'A statement timeout is written into the SELECT it limits, so the statement has to open with it,'
                . ' or with a WITH clause followed by it.',
            ),
        };

        return match ($this->dialect()) {
            Dialect::MySQL => substr($sql, 0, $at) . $opening . '/*+ MAX_EXECUTION_TIME(' . $timeoutMs . ') */ '
                . substr($statement, \strlen($opening)),
            Dialect::MariaDB => 'SET STATEMENT max_statement_time = '
                . \sprintf('%.3F', $timeoutMs / 1000) . ' FOR ' . $sql,
        };
    }

    /**
     * Prepare and execute $sql with $bindings, wrapping any PDOException.
     *
     * @param  string                   $sql      SQL statement
     * @param  array<int|string, mixed> $bindings Parameters to bind
     * @return PDOStatement             Executed statement
     * @throws DatabaseException        When the statement fails
     */
    private function prepareAndExecute(string $sql, #[SensitiveParameter] array $bindings): PDOStatement
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($bindings);

            return $stmt;
        } catch (PDOException $e) {
            $carried = $this->redactsExceptionBindings
                ? array_map(static fn (): string => '[redacted]', $bindings)
                : $bindings;

            throw $this->noteFailure($this->classifyFailure($e, $sql, $carried));
        }
    }

    /**
     * Whether elapsed-time measurement is required for the upcoming query.
     *
     * Returns true only when a logger is set and at least one option that
     * consumes `elapsed_ms` is enabled. Lets query() / statement() skip both
     * `microtime(true)` calls in the default config (no logger or both
     * options off), where the measurement would otherwise be dead work.
     *
     * @return bool
     */
    private function shouldMeasureElapsed(): bool
    {
        return $this->logger !== null
            && ($this->loggingOptions->logAllQueries
                || $this->loggingOptions->slowQueryThresholdMs !== null);
    }

    /**
     * Log a successful query at `warning` (slow) or `debug` (log_all_queries) level when applicable.
     *
     * Slow-query logging fires for SELECT-style queries only; statement() never
     * triggers it because the threshold is intended for read-path latency budgets.
     * The caller passes a non-null logger so this helper can encode the
     * shouldMeasureElapsed() invariant into its signature without re-checking.
     *
     * @param  LoggerInterface          $logger    Logger narrowed by the caller (non-null)
     * @param  string                   $sql       Executed SQL
     * @param  array<int|string, mixed> $bindings  Bound parameters (redacted in context per LoggingOptions)
     * @param  float                    $startTime microtime(true) at the start of the call
     * @param  bool                     $isSelect  True when invoked from query(); false from statement()
     * @return void
     */
    private function logQuerySuccess(
        LoggerInterface $logger,
        string $sql,
        #[SensitiveParameter]
        array $bindings,
        float $startTime,
        bool $isSelect,
    ): void {
        $elapsedMs = (microtime(true) - $startTime) * 1000;

        if ($isSelect
            && $this->loggingOptions->slowQueryThresholdMs !== null
            && $elapsedMs > $this->loggingOptions->slowQueryThresholdMs) {
            $logger->warning(
                'slow query',
                $this->buildLogContext($sql, $bindings) + ['elapsed_ms' => $elapsedMs],
            );

            return;
        }

        if ($this->loggingOptions->logAllQueries) {
            $logger->debug(
                'query executed',
                $this->buildLogContext($sql, $bindings) + ['elapsed_ms' => $elapsedMs],
            );
        }
    }

    /**
     * Log a failed query at `error` level. Failure logging is unconditional once a logger is injected.
     *
     * @param  string                   $sql      SQL that failed
     * @param  array<int|string, mixed> $bindings Bound parameters (redacted in context per LoggingOptions)
     * @param  DatabaseException        $e        The wrapped failure (carries sqlState / driverCode)
     * @return void
     */
    private function logQueryFailure(string $sql, #[SensitiveParameter] array $bindings, DatabaseException $e): void
    {
        if ($this->logger === null) {
            return;
        }

        $this->logger->error(
            $e->getMessage(),
            $this->buildLogContext($sql, $bindings) + [
                'sqlstate'    => $e->sqlState,
                'driver_code' => $e->driverCode,
            ],
        );
    }

    /**
     * Build the log context fields shared between success and failure records.
     *
     * Bindings are replaced with the `[redacted]` sentinel string when
     * `log_bindings` is false. Dialect is included only when already detected
     * to avoid triggering an extra `SELECT VERSION()` from a failure log path.
     *
     * @param  string                   $sql      SQL being logged
     * @param  array<int|string, mixed> $bindings Bound parameters
     * @return array<string, mixed>     Context map with sql / bindings / connection_name / optional dialect
     */
    private function buildLogContext(string $sql, #[SensitiveParameter] array $bindings): array
    {
        $context = [
            'sql'             => $sql,
            'bindings'        => $this->loggingOptions->logBindings ? $bindings : '[redacted]',
            'connection_name' => $this->connectionName,
        ];

        if ($this->dialect !== null) {
            $context['dialect'] = $this->dialect->name;
        }

        return $context;
    }
}
