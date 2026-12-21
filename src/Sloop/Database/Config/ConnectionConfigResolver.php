<?php

declare(strict_types=1);

namespace Sloop\Database\Config;

use BcMath\Number;
use PDO;
use Pdo\Mysql as PdoMysql;
use Sloop\Database\CastMode;
use Sloop\Database\Exception\DatabaseConfigException;

/**
 * Pure transformation: connection config array → ValidatedConfig / PoolConfig → DSN / PDO options.
 *
 * Separated from ConnectionManager so that config interpretation can be
 * unit-tested without instantiating PDO.
 *
 * @internal
 */
final class ConnectionConfigResolver
{
    /**
     * Config keys recognized at the single-connection level (a primary or one replica entry).
     *
     * Pool-level keys (`read`, `health_check`, etc.) are listed separately in ALLOWED_POOL_KEYS.
     *
     * @var list<string>
     */
    private const array ALLOWED_KEYS = [
        'driver',
        'host',
        'port',
        'database',
        'username',
        'password',
        'charset',
        'collation',
        'connect_timeout_seconds',
        'read_timeout_seconds',
        'options',
    ];

    /**
     * Pool-level config keys: ALLOWED_KEYS plus pool-only keys.
     *
     * Pool-only keys MUST NOT appear inside `read[]` elements; they apply
     * to the pool as a whole, not per replica.
     *
     * @var list<string>
     */
    private const array ALLOWED_POOL_KEYS = [
        'driver',
        'host',
        'port',
        'database',
        'username',
        'password',
        'charset',
        'collation',
        'connect_timeout_seconds',
        'read_timeout_seconds',
        'options',
        'read',
        'health_check',
        'dead_cache_ttl_seconds',
        'replica_selector',
        'max_connection_attempts',
        'log_bindings',
        'log_all_queries',
        'slow_query_threshold_ms',
        'query_timeout_ms',
        'persistent',
        'prefix',
        'casts',
        'strict_mode',
        'migrations_table',
    ];

    /**
     * Required config keys; absence causes DatabaseConfigException.
     *
     * @var list<string>
     */
    private const array REQUIRED_KEYS = ['driver', 'host', 'database'];

    /**
     * Accepted drivers (currently only MySQL/MariaDB via mysql driver).
     *
     * @var list<string>
     */
    private const array ALLOWED_DRIVERS = ['mysql'];

    /**
     * Charsets a connection may use.
     *
     * The framework quotes identifiers by wrapping them in backticks and
     * doubling the backticks inside, which is a byte for byte rewrite. Under a
     * charset whose multi-byte characters can end in the byte 0x60, the server
     * reads that byte as part of the preceding character, so an identifier can
     * close where the framework did not intend it to and the text after it is
     * parsed as SQL. That needs no backtick and no invalid UTF-8 in the
     * identifier itself, so it cannot be caught on the identifier side.
     *
     * Built from `SHOW CHARACTER SET` on MySQL 8.0.46 and MariaDB 10.11.18,
     * minus the ones where the server itself reports that some lead byte pairs
     * with 0x60 into a single character (big5, cp932, gb18030, gbk, sjis), and
     * minus ucs2, utf16, utf16le and utf32, which the server refuses as a
     * client charset in the first place. `utf8` is added by hand: it is an
     * accepted alias of utf8mb3 that `SHOW CHARACTER SET` does not list.
     *
     * Names are compared without regard to case, because the server accepts
     * `UTF8MB4` as readily as `utf8mb4`.
     *
     * Kept in the order MySQL's `SHOW CHARACTER SET` prints, so that a later
     * diff against that output still shows whether anything was dropped or
     * slipped in. MariaDB prints the same rows minus gb18030, in charset id
     * order, so sort both sides first when diffing against it.
     *
     * @var list<string>
     */
    private const array ALLOWED_CHARSETS = [
        'armscii8',
        'ascii',
        'binary',
        'cp1250',
        'cp1251',
        'cp1256',
        'cp1257',
        'cp850',
        'cp852',
        'cp866',
        'dec8',
        'eucjpms',
        'euckr',
        'gb2312',
        'geostd8',
        'greek',
        'hebrew',
        'hp8',
        'keybcs2',
        'koi8r',
        'koi8u',
        'latin1',
        'latin2',
        'latin5',
        'latin7',
        'macce',
        'macroman',
        'swe7',
        'tis620',
        'ujis',
        'utf8',
        'utf8mb3',
        'utf8mb4',
    ];

    /**
     * Default TCP connect timeout in seconds when config omits the key.
     *
     * @var int
     */
    private const int DEFAULT_CONNECT_TIMEOUT_SECONDS = 2;

    /**
     * Default charset when config omits the key.
     *
     * @var string
     */
    private const string DEFAULT_CHARSET = 'utf8mb4';

    /**
     * Default health check ON when omitted.
     *
     * @var bool
     */
    private const bool DEFAULT_HEALTH_CHECK = true;

    /**
     * Default TTL for dead-cache entries when omitted.
     *
     * @var int
     */
    private const int DEFAULT_DEAD_CACHE_TTL_SECONDS = 300;

    /**
     * Default replica selector when omitted.
     *
     * @var string
     */
    private const string DEFAULT_REPLICA_SELECTOR = 'random';

    /**
     * Default for `log_bindings` when omitted: bindings appear in log context and query exceptions.
     *
     * @var bool
     */
    private const bool DEFAULT_LOG_BINDINGS = true;

    /**
     * Default for `log_all_queries` when omitted: only failures and slow queries are logged.
     *
     * @var bool
     */
    private const bool DEFAULT_LOG_ALL_QUERIES = false;

    /**
     * Default for `persistent` when omitted: PDO::ATTR_PERSISTENT is not set.
     *
     * @var bool
     */
    private const bool DEFAULT_PERSISTENT = false;

    /**
     * Default for `strict_mode` when omitted: a statement without a WHERE clause runs as written.
     *
     * @var bool
     */
    private const bool DEFAULT_STRICT_MODE = false;

    /**
     * Default name of the table that records which migrations have run.
     *
     * @var string
     */
    private const string DEFAULT_MIGRATIONS_TABLE = 'migrations';

    /**
     * Default table prefix when omitted: table names are used as written.
     *
     * @var string
     */
    private const string DEFAULT_PREFIX = '';

    /**
     * Default cast mode when omitted: values stay as the driver returned them.
     */
    private const CastMode DEFAULT_CASTS = CastMode::Off;

    /**
     * Validate a single-connection config and return a typed ValidatedConfig.
     *
     * Public entry point for single-connection validation and the per-entry
     * primitive used internally by validatePool() for the primary and each replica.
     *
     * Accepts array-key keys (string|int) so that integer keys from
     * mistakenly written list-style config can be detected and rejected.
     *
     * @param  string                  $name   Connection name for error messages
     * @param  array<array-key, mixed> $config Raw config array (may contain non-string keys)
     * @return ValidatedConfig         Validated, typed view of the config
     * @throws DatabaseConfigException When any key is unknown, a required key is missing, or a value has the wrong type or is not allowed
     */
    public static function validate(string $name, array $config): ValidatedConfig
    {
        self::assertNoUnknownKeys($name, $config);
        self::assertRequiredKeysPresent($name, $config);

        return new ValidatedConfig(
            driver:                self::extractDriver($name, $config),
            host:                  self::extractDsnSafeString($name, $config, 'host'),
            port:                  self::extractOptionalInt($name, $config, 'port'),
            database:              self::extractDsnSafeString($name, $config, 'database'),
            username:              self::extractOptionalNullableString($name, $config, 'username'),
            password:              self::extractOptionalNullableString($name, $config, 'password'),
            charset:               self::extractOptionalCharset($name, $config),
            collation:             self::extractOptionalIdentifier($name, $config, 'collation'),
            connectTimeoutSeconds: self::extractOptionalPositiveInt($name, $config, 'connect_timeout_seconds'),
            readTimeoutSeconds:    self::extractOptionalPositiveInt($name, $config, 'read_timeout_seconds'),
            options:               self::extractOptions($name, $config),
        );
    }

    /**
     * Validate a pool config (primary + optional replicas + pool-level behavior keys).
     *
     * Replica entries inherit primary's single-connection keys; each replica
     * entry MAY override `host` / `port` / etc. Pool-level keys (`read`,
     * `health_check`, `dead_cache_ttl_seconds`, `replica_selector`,
     * `max_connection_attempts`) MUST NOT appear inside `read[]` entries.
     *
     * @param  string                  $name   Pool name (the connections.<name> key)
     * @param  array<array-key, mixed> $config Raw pool config array
     * @return PoolConfig              Validated pool with primary + replicas + behavior settings
     * @throws DatabaseConfigException When any key is unknown, required key is missing, a value has the wrong type or is not allowed, an entry's read_timeout_seconds x 1000 is not greater than query_timeout_ms, or casts is CastMode::Full without the bcmath extension
     */
    public static function validatePool(string $name, array $config): PoolConfig
    {
        self::assertNoUnknownPoolKeys($name, $config);

        $primarySingleConfig = self::extractSingleConnectionConfig($config);
        $primary             = self::validate($name, $primarySingleConfig);

        $replicas = self::extractReplicas($name, $config, $primarySingleConfig);

        $healthCheck     = self::extractOptionalHealthCheck($name, $config) ?? self::DEFAULT_HEALTH_CHECK;
        $deadCacheTtl    = self::extractOptionalPositiveInt($name, $config, 'dead_cache_ttl_seconds') ?? self::DEFAULT_DEAD_CACHE_TTL_SECONDS;
        $selector        = self::extractOptionalReplicaSelector($name, $config) ?? self::DEFAULT_REPLICA_SELECTOR;
        $maxAttempts     = self::extractOptionalPositiveInt($name, $config, 'max_connection_attempts') ?? (\count($replicas) + 1);
        $logBindings     = self::extractBool($name, $config, 'log_bindings', self::DEFAULT_LOG_BINDINGS);
        $logAllQueries   = self::extractBool($name, $config, 'log_all_queries', self::DEFAULT_LOG_ALL_QUERIES);
        $slowThresholdMs = self::extractOptionalPositiveInt($name, $config, 'slow_query_threshold_ms');
        $queryTimeoutMs  = self::extractOptionalPositiveInt($name, $config, 'query_timeout_ms');
        if ($queryTimeoutMs !== null) {
            self::assertReadTimeoutOutlastsQueryTimeout($name, $primary, $replicas, $queryTimeoutMs);
        }
        $persistent      = self::extractBool($name, $config, 'persistent', self::DEFAULT_PERSISTENT);
        $prefix          = self::extractOptionalPrefix($name, $config) ?? self::DEFAULT_PREFIX;
        $casts           = self::extractOptionalCastMode($name, $config) ?? self::DEFAULT_CASTS;
        $strictMode      = self::extractBool($name, $config, 'strict_mode', self::DEFAULT_STRICT_MODE);
        $migrationsTable = self::extractOptionalMigrationsTable($name, $config) ?? self::DEFAULT_MIGRATIONS_TABLE;

        return new PoolConfig(
            name:                  $name,
            primary:               $primary,
            replicas:              $replicas,
            healthCheck:           $healthCheck,
            deadCacheTtlSeconds:   $deadCacheTtl,
            replicaSelector:       $selector,
            maxConnectionAttempts: $maxAttempts,
            logBindings:           $logBindings,
            logAllQueries:         $logAllQueries,
            slowQueryThresholdMs:  $slowThresholdMs,
            queryTimeoutMs:        $queryTimeoutMs,
            persistent:            $persistent,
            prefix:                $prefix,
            casts:                 $casts,
            strictMode:            $strictMode,
            migrationsTable:       $migrationsTable,
        );
    }

    /**
     * Reject a read timeout that would cut a statement before the query timeout stops it.
     *
     * The read timeout drops the connection (error 2006) while the query
     * timeout only ends the statement, so the read timeout has to be the
     * longer of the two for the query timeout to take effect. Checked for the
     * primary and every replica, because a `read[]` entry may set its own
     * read timeout.
     *
     * @param  string                  $name           Pool name for error messages
     * @param  ValidatedConfig         $primary        Validated primary entry
     * @param  list<ValidatedConfig>   $replicas       Validated replica entries
     * @param  int                     $queryTimeoutMs Pool query timeout in milliseconds
     * @return void
     * @throws DatabaseConfigException When an entry's read_timeout_seconds x 1000 is not greater than query_timeout_ms
     */
    private static function assertReadTimeoutOutlastsQueryTimeout(string $name, ValidatedConfig $primary, array $replicas, int $queryTimeoutMs): void
    {
        $entries = ['' => $primary];
        foreach ($replicas as $index => $replica) {
            $entries['.read[' . $index . ']'] = $replica;
        }

        foreach ($entries as $suffix => $entry) {
            if ($entry->readTimeoutSeconds !== null && $entry->readTimeoutSeconds * 1000 <= $queryTimeoutMs) {
                throw new DatabaseConfigException(
                    'Connection [' . $name . $suffix . ']: config key "read_timeout_seconds" ('
                        . $entry->readTimeoutSeconds . ' s) must be longer than "query_timeout_ms" ('
                        . $queryTimeoutMs . ' ms); otherwise the connection is dropped before the query timeout stops the statement.',
                );
            }
        }
    }

    /**
     * Build a PDO DSN string from a validated config.
     *
     * @param  ValidatedConfig $config Validated config (constructed via validate())
     * @return string          DSN suitable for `new PDO($dsn, ...)`
     */
    public static function resolveDsn(ValidatedConfig $config): string
    {
        // Use the validated driver rather than a literal, so that adding another
        // supported driver does not leave this line stuck on mysql.
        $dsn = $config->driver . ':host=' . $config->host;
        if ($config->port !== null) {
            $dsn .= ';port=' . $config->port;
        }
        $dsn .= ';dbname=' . $config->database;

        return $dsn;
    }

    /**
     * Build the PDO options array from a validated config.
     *
     * Caller-supplied `options` entries win over the defaults assembled here,
     * except for INIT_COMMAND, which extractOptions() refuses outright.
     * Connection::open() then merges sloop's own PDO defaults below everything.
     *
     * @param  ValidatedConfig   $config Validated config (constructed via validate())
     * @return array<int, mixed> PDO attribute keys → values
     */
    public static function resolvePdoOptions(ValidatedConfig $config): array
    {
        $options = [
            PDO::ATTR_TIMEOUT           => $config->connectTimeoutSeconds ?? self::DEFAULT_CONNECT_TIMEOUT_SECONDS,
            PdoMysql::ATTR_INIT_COMMAND => self::buildInitCommand($config),
        ];

        // array_replace, not array_merge: merge renumbers integer keys from 0,
        // which would turn a PDO attribute constant into a different attribute.
        return array_replace($options, $config->options);
    }

    /**
     * Build the SET NAMES ... [COLLATE ...] init command.
     *
     * @param  ValidatedConfig $config Validated config
     * @return string
     */
    private static function buildInitCommand(ValidatedConfig $config): string
    {
        $charset = $config->charset ?? self::DEFAULT_CHARSET;
        $command = 'SET NAMES ' . $charset;
        if ($config->collation !== null) {
            $command .= ' COLLATE ' . $config->collation;
        }

        return $command;
    }

    /**
     * Reject any config key not in ALLOWED_KEYS (including non-string keys).
     *
     * @param  string                  $name   Connection name for error messages
     * @param  array<array-key, mixed> $config Raw config array
     * @return void
     * @throws DatabaseConfigException When an unknown or non-string key is present
     */
    private static function assertNoUnknownKeys(string $name, array $config): void
    {
        foreach (array_keys($config) as $key) {
            if (!\is_string($key) || !\in_array($key, self::ALLOWED_KEYS, true)) {
                throw new DatabaseConfigException(
                    'Connection [' . $name . ']: unsupported config key "' . $key . '".',
                );
            }
        }
    }

    /**
     * Reject when any of REQUIRED_KEYS is absent from the config.
     *
     * @param  string                  $name   Connection name for error messages
     * @param  array<array-key, mixed> $config Raw config array
     * @return void
     * @throws DatabaseConfigException When a required key is missing
     */
    private static function assertRequiredKeysPresent(string $name, array $config): void
    {
        foreach (self::REQUIRED_KEYS as $required) {
            if (!\array_key_exists($required, $config)) {
                throw new DatabaseConfigException(
                    'Connection [' . $name . ']: missing required config key "' . $required . '".',
                );
            }
        }
    }

    /**
     * Extract the driver value, ensuring it is a string in ALLOWED_DRIVERS.
     *
     * @param  string                  $name   Connection name for error messages
     * @param  array<array-key, mixed> $config Raw config array
     * @return string
     * @throws DatabaseConfigException When driver is not a string or not in ALLOWED_DRIVERS
     */
    private static function extractDriver(string $name, array $config): string
    {
        $driver = self::extractRequiredString($name, $config, 'driver');
        if (!\in_array($driver, self::ALLOWED_DRIVERS, true)) {
            throw new DatabaseConfigException(
                'Connection [' . $name . ']: unsupported driver "' . $driver . '". Only \'mysql\' is supported.',
            );
        }

        return $driver;
    }

    /**
     * Extract a required string-typed config value.
     *
     * @param  string                  $name   Connection name for error messages
     * @param  array<array-key, mixed> $config Config array
     * @param  string                  $key    Key to extract
     * @return string
     * @throws DatabaseConfigException When the value is not a string
     */
    private static function extractRequiredString(string $name, array $config, string $key): string
    {
        $value = $config[$key];
        if (!\is_string($value)) {
            throw new DatabaseConfigException(
                'Connection [' . $name . ']: config key "' . $key . '" must be a string.',
            );
        }

        return $value;
    }

    /**
     * Extract a required string that is embedded verbatim into the PDO DSN.
     *
     * `;` and `=` are DSN metacharacters: a tainted value such as
     * `host=x;unix_socket=/tmp/evil.sock` could otherwise append extra DSN
     * keys and redirect the connection.
     *
     * @param  string                  $name   Connection name for error context
     * @param  array<array-key, mixed> $config Config array
     * @param  string                  $key    Config key to extract
     * @return string
     * @throws DatabaseConfigException When the value is not a string or contains `;`, `=`, or a NUL byte
     */
    private static function extractDsnSafeString(string $name, array $config, string $key): string
    {
        $value = self::extractRequiredString($name, $config, $key);
        if (preg_match('/[;=\0]/', $value) === 1) {
            throw new DatabaseConfigException(
                'Connection [' . $name . ']: config key "' . $key . '" must not contain ";", "=", or NUL.',
            );
        }

        return $value;
    }

    /**
     * Extract an optional integer-typed config value, returning null when absent.
     *
     * @param  string                  $name   Connection name for error messages
     * @param  array<array-key, mixed> $config Config array
     * @param  string                  $key    Key to extract
     * @return int|null
     * @throws DatabaseConfigException When the value is present but not an int
     */
    private static function extractOptionalInt(string $name, array $config, string $key): ?int
    {
        if (!\array_key_exists($key, $config)) {
            return null;
        }

        $value = $config[$key];
        if (!\is_int($value)) {
            throw new DatabaseConfigException(
                'Connection [' . $name . ']: config key "' . $key . '" must be an integer.',
            );
        }

        return $value;
    }

    /**
     * Extract an optional nullable-string config value.
     *
     * @param  string                  $name   Connection name for error messages
     * @param  array<array-key, mixed> $config Config array
     * @param  string                  $key    Key to extract
     * @return string|null
     * @throws DatabaseConfigException When the value is present but not null and not a string
     */
    private static function extractOptionalNullableString(string $name, array $config, string $key): ?string
    {
        if (!\array_key_exists($key, $config)) {
            return null;
        }

        $value = $config[$key];
        if ($value !== null && !\is_string($value)) {
            throw new DatabaseConfigException(
                'Connection [' . $name . ']: config key "' . $key . '" must be a string or null.',
            );
        }

        return $value;
    }

    /**
     * Extract an optional identifier-string (charset/collation) restricted to alphanumeric + underscore.
     *
     * Restricting to ASCII alphanumeric + underscore is sufficient for MySQL
     * charset / collation names and prevents injection via INIT_COMMAND.
     * Anchored with \A and \z rather than ^ and $, because $ also matches
     * before a trailing newline and would let one through.
     *
     * @param  string                  $name   Connection name for error messages
     * @param  array<array-key, mixed> $config Config array
     * @param  string                  $key    Key to extract
     * @return string|null
     * @throws DatabaseConfigException When the value is present but not a valid identifier
     */
    private static function extractOptionalIdentifier(string $name, array $config, string $key): ?string
    {
        if (!\array_key_exists($key, $config)) {
            return null;
        }

        $value = $config[$key];
        if (!\is_string($value)) {
            throw new DatabaseConfigException(
                'Connection [' . $name . ']: config key "' . $key . '" must be a string.',
            );
        }

        if (preg_match('/\A[a-zA-Z0-9_]+\z/', $value) !== 1) {
            throw new DatabaseConfigException(
                'Connection [' . $name . ']: config key "' . $key . '" must contain only alphanumeric and underscore characters, got "' . $value . '".',
            );
        }

        return $value;
    }

    /**
     * Extract the optional `charset`, restricted to the charsets that keep identifier quoting intact.
     *
     * @param  string                  $name   Connection name for error messages
     * @param  array<array-key, mixed> $config Config array
     * @return string|null
     * @throws DatabaseConfigException When the value is not a valid identifier, or names a charset that is not allowed
     */
    private static function extractOptionalCharset(string $name, array $config): ?string
    {
        $charset = self::extractOptionalIdentifier($name, $config, 'charset');

        if ($charset !== null && !\in_array(strtolower($charset), self::ALLOWED_CHARSETS, true)) {
            throw new DatabaseConfigException(
                'Connection [' . $name . ']: unsupported charset "' . $charset . '". Only charsets that the server accepts as a client charset, '
                . 'and whose multi-byte characters cannot end in a backtick byte, are allowed.',
            );
        }

        return $charset;
    }

    /**
     * Extract the optional `prefix`, returning null when absent.
     *
     * The prefix is concatenated onto a table name before the name is quoted,
     * so it is held to the same shape as an identifier the framework writes
     * itself. Unlike charset and collation, the empty string is meaningful: it
     * is the explicit way to say that table names are used as written.
     *
     * @param  string                  $name   Pool name for error messages
     * @param  array<array-key, mixed> $config Pool config array
     * @return string|null
     * @throws DatabaseConfigException When the value is not a string, or is not alphanumeric and underscore
     */
    private static function extractOptionalPrefix(string $name, array $config): ?string
    {
        if (!\array_key_exists('prefix', $config)) {
            return null;
        }

        $value = $config['prefix'];
        if (!\is_string($value)) {
            throw new DatabaseConfigException(
                'Connection [' . $name . ']: config key "prefix" must be a string.',
            );
        }

        if (preg_match('/\A[a-zA-Z0-9_]*\z/', $value) !== 1) {
            throw new DatabaseConfigException(
                'Connection [' . $name . ']: config key "prefix" must contain only alphanumeric and underscore characters, got "' . $value . '".',
            );
        }

        return $value;
    }

    /**
     * Extract the optional `migrations_table`, returning null when absent.
     *
     * Held to the same characters as `prefix`, since both end up in a table
     * name the framework writes. Unlike `prefix`, an empty value names no table
     * at all, so it is refused rather than read as "none".
     *
     * @param  string                  $name   Pool name for error messages
     * @param  array<array-key, mixed> $config Pool config array
     * @return string|null
     * @throws DatabaseConfigException When the value is not a string, or is not one or more alphanumeric and underscore characters
     */
    private static function extractOptionalMigrationsTable(string $name, array $config): ?string
    {
        if (!\array_key_exists('migrations_table', $config)) {
            return null;
        }

        $value = $config['migrations_table'];
        if (!\is_string($value)) {
            throw new DatabaseConfigException(
                'Connection [' . $name . ']: config key "migrations_table" must be a string.',
            );
        }

        if (preg_match('/\A[a-zA-Z0-9_]+\z/', $value) !== 1) {
            throw new DatabaseConfigException(
                'Connection [' . $name . ']: config key "migrations_table" must be one or more alphanumeric and underscore characters, got "' . $value . '".',
            );
        }

        return $value;
    }

    /**
     * Extract the optional `casts`, returning null when absent.
     *
     * The value is the enum case itself rather than its name. Config files are
     * PHP here, so a caller can write the case, and taking only the case means
     * a misspelling is a fatal where it is written instead of a message from
     * this method.
     *
     * @param  string                  $name   Pool name for error messages
     * @param  array<array-key, mixed> $config Pool config array
     * @return CastMode|null           The configured mode, or null when the key is absent
     * @throws DatabaseConfigException When the value is not a CastMode case, or is CastMode::Full without the bcmath extension
     */
    private static function extractOptionalCastMode(string $name, array $config): ?CastMode
    {
        if (!\array_key_exists('casts', $config)) {
            return null;
        }

        $value = $config['casts'];
        if (!$value instanceof CastMode) {
            throw new DatabaseConfigException(
                'Connection [' . $name . ']: config key "casts" must be a ' . CastMode::class . ' case.',
            );
        }

        if ($value === CastMode::Full && !class_exists(Number::class)) {
            throw new DatabaseConfigException('Connection [' . $name . ']: config key "casts" is CastMode::Full, which needs the bcmath extension.');
        }

        return $value;
    }

    /**
     * Extract the optional `options` array, returning [] when absent.
     *
     * The `options` key is the only one that requires an int-keyed array
     * (PDO::ATTR_* constants), so the check is specialized rather than
     * parameterized by key name.
     *
     * ATTR_INIT_COMMAND is refused here. It is the statement the framework
     * assembles from `charset` and `collation`, and letting it be overwritten
     * would put the connection on a charset the allow list never saw, which is
     * the premise identifier quoting rests on. It is also the only route by
     * which arbitrary SQL runs at connect time.
     *
     * @param  string                  $name   Connection name for error messages
     * @param  array<array-key, mixed> $config Config array
     * @return array<int, mixed>       Caller-supplied PDO attribute overrides
     * @throws DatabaseConfigException When `options` is present but not an int-keyed array, or sets ATTR_INIT_COMMAND
     */
    private static function extractOptions(string $name, array $config): array
    {
        if (!\array_key_exists('options', $config)) {
            return [];
        }

        $value = $config['options'];
        if (!\is_array($value)) {
            throw new DatabaseConfigException(
                'Connection [' . $name . ']: config key "options" must be an array.',
            );
        }

        $extracted = [];
        foreach ($value as $key => $element) {
            if (!\is_int($key)) {
                throw new DatabaseConfigException(
                    'Connection [' . $name . ']: config key "options" must be an array with integer (PDO::ATTR_*) keys.',
                );
            }
            if ($key === PdoMysql::ATTR_INIT_COMMAND) {
                throw new DatabaseConfigException(
                    'Connection [' . $name . ']: config key "options" must not set Pdo\\Mysql::ATTR_INIT_COMMAND. '
                    . 'Use the "charset" and "collation" keys instead.',
                );
            }
            $extracted[$key] = $element;
        }

        return $extracted;
    }

    /**
     * Reject any pool config key not in ALLOWED_POOL_KEYS (including non-string keys).
     *
     * @param  string                  $name   Pool name for error messages
     * @param  array<array-key, mixed> $config Raw pool config array
     * @return void
     * @throws DatabaseConfigException When an unknown or non-string key is present at the pool level
     */
    private static function assertNoUnknownPoolKeys(string $name, array $config): void
    {
        foreach (array_keys($config) as $key) {
            if (!\is_string($key) || !\in_array($key, self::ALLOWED_POOL_KEYS, true)) {
                throw new DatabaseConfigException(
                    'Connection [' . $name . ']: unsupported config key "' . $key . '".',
                );
            }
        }
    }

    /**
     * Extract only the single-connection keys from a pool config (drops pool-only keys).
     *
     * Used to feed the primary entry into validate() and to merge into each replica.
     *
     * @param  array<array-key, mixed> $poolConfig Raw pool config array
     * @return array<string, mixed>    Subset containing only single-connection keys present in $poolConfig
     */
    private static function extractSingleConnectionConfig(array $poolConfig): array
    {
        $result = [];
        foreach (self::ALLOWED_KEYS as $key) {
            if (\array_key_exists($key, $poolConfig)) {
                $result[$key] = $poolConfig[$key];
            }
        }

        return $result;
    }

    /**
     * Validate the `read` array and produce a list of ValidatedConfig replicas.
     *
     * Each replica entry inherits the primary's single-connection keys, with
     * the replica's explicit keys overriding. Pool-only keys (e.g. `health_check`)
     * appearing inside a replica entry are rejected so typos surface immediately.
     *
     * @param  string                  $name                Pool name for error messages
     * @param  array<array-key, mixed> $poolConfig          Raw pool config array
     * @param  array<string, mixed>    $primarySingleConfig Primary's single-connection key subset (used for inheritance)
     * @return list<ValidatedConfig>   Validated replicas in declaration order (empty when `read` is absent)
     * @throws DatabaseConfigException When `read` is malformed or any replica entry is invalid
     */
    private static function extractReplicas(string $name, array $poolConfig, array $primarySingleConfig): array
    {
        if (!\array_key_exists('read', $poolConfig)) {
            return [];
        }

        $read = $poolConfig['read'];
        if (!\is_array($read)) {
            throw new DatabaseConfigException(
                'Connection [' . $name . ']: config key "read" must be an array.',
            );
        }

        $replicas = [];
        foreach ($read as $index => $replicaOverride) {
            if (!\is_int($index)) {
                throw new DatabaseConfigException(
                    'Connection [' . $name . ']: "read" must be a list with integer keys, got string key "' . $index . '".',
                );
            }
            if (!\is_array($replicaOverride)) {
                throw new DatabaseConfigException(
                    'Connection [' . $name . ']: "read[' . $index . ']" must be an array.',
                );
            }

            foreach (array_keys($replicaOverride) as $replicaKey) {
                if (!\is_string($replicaKey) || !\in_array($replicaKey, self::ALLOWED_KEYS, true)) {
                    throw new DatabaseConfigException(
                        'Connection [' . $name . ']: "read[' . $index . ']" has unsupported key "' . $replicaKey . '". Pool-level keys must be set on the pool itself, not inside read[].',
                    );
                }
            }

            $merged     = array_merge($primarySingleConfig, $replicaOverride);
            $replicas[] = self::validate($name . '.read[' . $index . ']', $merged);
        }

        return $replicas;
    }

    /**
     * Extract the optional `health_check` bool, returning null when absent.
     *
     * @param  string                  $name   Pool name for error messages
     * @param  array<array-key, mixed> $config Pool config array
     * @return bool|null
     * @throws DatabaseConfigException When the value is present but not a bool
     */
    private static function extractOptionalHealthCheck(string $name, array $config): ?bool
    {
        if (!\array_key_exists('health_check', $config)) {
            return null;
        }

        $value = $config['health_check'];
        if (!\is_bool($value)) {
            throw new DatabaseConfigException(
                'Connection [' . $name . ']: config key "health_check" must be a boolean.',
            );
        }

        return $value;
    }

    /**
     * Extract an optional replica selector identifier.
     *
     * Which identifiers are valid is decided by the contents of
     * ReplicaSelectorRegistry, so only the type is checked here. The accepted
     * values are deliberately not fixed in this class so that callers can
     * register their own strategies; unregistered identifiers are rejected by
     * ConnectionManager while resolving the pool.
     *
     * @param  string                  $name   Pool name for error messages
     * @param  array<array-key, mixed> $config Pool config array
     * @return string|null
     * @throws DatabaseConfigException When the value is present but not a string
     */
    private static function extractOptionalReplicaSelector(string $name, array $config): ?string
    {
        if (!\array_key_exists('replica_selector', $config)) {
            return null;
        }

        $value = $config['replica_selector'];
        if (!\is_string($value)) {
            throw new DatabaseConfigException(
                'Connection [' . $name . ']: config key "replica_selector" must be a string.',
            );
        }
        return $value;
    }

    /**
     * Extract an optional bool-typed config value, returning null when absent.
     *
     * @param  string                  $name   Pool name for error messages
     * @param  array<array-key, mixed> $config Pool config array
     * @param  string                  $key    Key to extract
     * @return bool|null
     * @throws DatabaseConfigException When the value is present but not a bool
     */
    private static function extractOptionalBool(string $name, array $config, string $key): ?bool
    {
        if (!\array_key_exists($key, $config)) {
            return null;
        }

        $value = $config[$key];
        if (!\is_bool($value)) {
            throw new DatabaseConfigException(
                'Connection [' . $name . ']: config key "' . $key . '" must be a boolean.',
            );
        }

        return $value;
    }

    /**
     * Extract a boolean config value, falling back to the key's default when it is absent.
     *
     * The pool carries several booleans whose absence means a documented
     * default rather than "unset", so the fallback lives here instead of being
     * spelled out at each call site.
     *
     * @param  string                  $name    Pool name for error messages
     * @param  array<array-key, mixed> $config  Pool config array
     * @param  string                  $key     Key to extract
     * @param  bool                    $default Value the key stands for when it is absent
     * @return bool                    The configured value, or the default
     * @throws DatabaseConfigException When the key is present but not a boolean
     */
    private static function extractBool(string $name, array $config, string $key, bool $default): bool
    {
        return self::extractOptionalBool($name, $config, $key) ?? $default;
    }

    /**
     * Extract an optional positive-integer config value (>= 1), returning null when absent or explicitly null.
     *
     * Explicit null is accepted so config authors can disable a feature by
     * writing `'key' => null` (mirroring docs that document null as the
     * "off" or "use default" sentinel) without triggering a type error.
     *
     * @param  string                  $name   Pool name for error messages
     * @param  array<array-key, mixed> $config Pool config array
     * @param  string                  $key    Key to extract
     * @return int|null
     * @throws DatabaseConfigException When the value is non-null and not an integer, or is less than 1
     */
    private static function extractOptionalPositiveInt(string $name, array $config, string $key): ?int
    {
        if (!\array_key_exists($key, $config)) {
            return null;
        }

        $value = $config[$key];
        if ($value === null) {
            return null;
        }
        if (!\is_int($value)) {
            throw new DatabaseConfigException(
                'Connection [' . $name . ']: config key "' . $key . '" must be an integer.',
            );
        }
        if ($value < 1) {
            throw new DatabaseConfigException(
                'Connection [' . $name . ']: config key "' . $key . '" must be >= 1, got ' . $value . '.',
            );
        }

        return $value;
    }
}
