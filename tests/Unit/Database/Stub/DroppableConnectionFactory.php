<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Database\Stub;

use LogicException;
use PDOException;
use Sloop\Database\Config\ValidatedConfig;
use Sloop\Database\Connection;
use Sloop\Database\Exception\DatabaseException;
use Sloop\Database\Exception\ExceptionFactory;
use Sloop\Database\Factory\ConnectionFactory;

/**
 * Test double that opens a new Connection on every call, over a handle kept per "host:port".
 *
 * A real factory builds a new Connection each time it is asked, also for the
 * health check of a replica that the manager already holds a connection to.
 * Sharing the handle is what lets a test make "the server" drop every
 * Connection opened to it at once. A server that is gone refuses to connect;
 * a session that was cut is replaced by a working one.
 */
final class DroppableConnectionFactory implements ConnectionFactory
{
    /**
     * Handles keyed by "host:port" (port = 0 when the config leaves it out).
     *
     * @var array<string, DroppableSqlite>
     */
    private array $handles = [];

    /**
     * How many Connections have been opened, keyed by "host:port".
     *
     * @var array<string, int>
     */
    private array $opened = [];

    /**
     * Register the handle every Connection to $host:$port is opened over.
     *
     * @param  string          $host   Host the test references
     * @param  int             $port   Port the test references (0 when the config leaves it out)
     * @param  DroppableSqlite $handle Handle to open Connections over
     * @return void
     */
    public function serve(string $host, int $port, DroppableSqlite $handle): void
    {
        $this->handles[$host . ':' . $port] = $handle;
    }

    /**
     * How many times a Connection to $host:$port has been asked for, whether or not it opened.
     *
     * @param  string $host Host the test references
     * @param  int    $port Port the test references (0 when the config leaves it out)
     * @return int
     */
    public function attempts(string $host, int $port): int
    {
        return $this->opened[$host . ':' . $port] ?? 0;
    }

    /**
     * Open a new Connection over the handle registered for the config's host:port.
     *
     * @param  ValidatedConfig   $config     Validated config the manager passes to the factory
     * @param  string            $name       Pool name
     * @param  bool              $persistent Persistent flag (unused)
     * @return Connection
     * @throws LogicException    When no handle is registered for the config's host:port
     * @throws DatabaseException When the server behind the handle is gone
     */
    public function make(ValidatedConfig $config, string $name, bool $persistent): Connection
    {
        $key = $config->host . ':' . ($config->port ?? 0);

        $this->opened[$key] = ($this->opened[$key] ?? 0) + 1;

        $handle = $this->handles[$key] ?? throw new LogicException('DroppableConnectionFactory: no handle for ' . $key);

        if ($handle->gone) {
            $e            = new PDOException('SQLSTATE[HY000] [2002] Connection refused');
            $e->errorInfo = ['HY000', 2002, 'Connection refused'];

            throw ExceptionFactory::fromPDOException($e, $name);
        }

        $handle->cut = false;

        return new Connection($handle, $name);
    }
}
