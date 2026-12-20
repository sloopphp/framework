<?php

declare(strict_types=1);

namespace Sloop\Database\Factory;

use Closure;
use PDO;
use Sloop\Database\Config\ConnectionConfigResolver;
use Sloop\Database\Config\ValidatedConfig;
use Sloop\Database\Connection;
use Sloop\Database\Exception\DatabaseConnectionException;

/**
 * Default ConnectionFactory: opens a real PDO connection via Connection::open().
 *
 * Resolves DSN and PDO options from the ValidatedConfig using
 * ConnectionConfigResolver, then delegates to Connection::open() for
 * the actual PDO instantiation. Production code path; tests typically
 * substitute a fake ConnectionFactory in the container instead.
 *
 * @internal
 */
final readonly class PdoConnectionFactory implements ConnectionFactory
{
    /**
     * The ini setting mysqlnd reads, when a connection is made, for how long a read may block.
     */
    private const string READ_TIMEOUT_INI = 'mysqlnd.net_read_timeout';

    /**
     * Opens the connection; Connection::open() unless a test supplies its own.
     *
     * @var Closure(string, string|null, string|null, array<int, mixed>, string): Connection
     */
    private Closure $opener;

    /**
     * Construct the factory.
     *
     * @param (Closure(string, string|null, string|null, array<int, mixed>, string): Connection)|null $opener Replacement for Connection::open(), for tests that observe the state around the connect; null uses Connection::open()
     */
    public function __construct(?Closure $opener = null)
    {
        $this->opener = $opener ?? Connection::open(...);
    }

    /**
     * Build a Connection by instantiating PDO from the validated config.
     *
     * The pool-level $persistent acts as the single source of truth for
     * ATTR_PERSISTENT: it always wins over any value the caller may have set
     * via the connection-level `options:` config key. This keeps the pool's
     * `persistent` flag the unambiguous knob users can reach for, instead of
     * letting an `options:` entry silently override it.
     *
     * When the config carries a read timeout, mysqlnd.net_read_timeout is set
     * to it for the connect alone and put back afterwards, whether or not the
     * connect succeeds. mysqlnd fixes the limit on the connection when it is
     * made, so the connection keeps it after the setting is put back.
     *
     * @param  ValidatedConfig             $config     Validated single-connection config
     * @param  string                      $name       Pool name used as the Connection identifier in error context
     * @param  bool                        $persistent Whether to open the connection with PDO::ATTR_PERSISTENT
     * @return Connection
     * @throws DatabaseConnectionException When the underlying PDO connection fails
     */
    public function make(ValidatedConfig $config, string $name, bool $persistent): Connection
    {
        $options = ConnectionConfigResolver::resolvePdoOptions($config);
        $options[PDO::ATTR_PERSISTENT] = $persistent;
        $dsn = ConnectionConfigResolver::resolveDsn($config);

        if ($config->readTimeoutSeconds === null) {
            return ($this->opener)($dsn, $config->username, $config->password, $options, $name);
        }

        $previous = (string) \ini_get(self::READ_TIMEOUT_INI);
        ini_set(self::READ_TIMEOUT_INI, (string) $config->readTimeoutSeconds);
        try {
            return ($this->opener)($dsn, $config->username, $config->password, $options, $name);
        } finally {
            ini_set(self::READ_TIMEOUT_INI, $previous);
        }
    }
}
