<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Database\Stub;

use PDO;
use Pdo\Sqlite;
use PDOException;
use PDOStatement;

/**
 * An in-memory SQLite handle that can be made to behave as if the server dropped it.
 *
 * Once $gone or $cut is true every statement, commit and rollback fails the way
 * MySQL and MariaDB answer on a connection the server has closed (error 2006).
 * The transaction state is left as it was, as PDO leaves it: inTransaction()
 * keeps answering true, also after a rollback that failed. $gone stands for a
 * server that is down, so no new connection opens either; $cut for a session
 * that was closed while the server stays up.
 */
final class DroppableSqlite extends Sqlite
{
    public bool $gone = false;

    public bool $cut = false;

    /**
     * How many statements, commits and rollbacks have been turned away, for whatever reason.
     */
    public int $turnedAway = 0;

    /**
     * Driver error code to fail the next statement with while the handle is up, or null for none.
     */
    public ?int $failNextWith = null;

    /**
     * Server version the handle reports, standing in for the one a MySQL or MariaDB server sends when it connects.
     */
    public string $serverVersion = '8.0.46';

    /**
     * Open an in-memory database with exceptions on and rows as associative arrays.
     */
    public static function open(): self
    {
        return new self('sqlite::memory:', null, null, [
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    /**
     * @param string                  $query   Statement to prepare
     * @param array<array-key, mixed> $options Driver options
     */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->failWhenGone();

        return parent::prepare($query, $options);
    }

    public function exec(string $statement): int|false
    {
        $this->failWhenGone();

        // The health check's ping. SQLite has no DO, and a server that is up answers it.
        if ($statement === 'DO 1') {
            return 0;
        }

        return parent::exec($statement);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->failWhenGone();

        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function commit(): bool
    {
        $this->failWhenGone();

        return parent::commit();
    }

    public function getAttribute(int $attribute): mixed
    {
        if ($attribute === PDO::ATTR_SERVER_VERSION) {
            return $this->serverVersion;
        }

        return parent::getAttribute($attribute);
    }

    public function rollBack(): bool
    {
        $this->failWhenGone();

        return parent::rollBack();
    }

    private function failWhenGone(): void
    {
        if ($this->failNextWith !== null) {
            $code               = $this->failNextWith;
            $this->failNextWith = null;
            $this->turnedAway++;

            $e            = new PDOException('SQLSTATE[HY000]: General error: ' . $code . ' refused');
            $e->errorInfo = ['HY000', $code, 'refused'];

            throw $e;
        }

        if (!$this->gone && !$this->cut) {
            return;
        }

        $this->turnedAway++;

        $e            = new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        $e->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];

        throw $e;
    }
}
