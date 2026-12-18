<?php

declare(strict_types=1);

namespace Sloop\Tests\Support;

use PDO;
use PDOException;

/**
 * A real PDO whose BEGIN fails, and whose ROLLBACK fails once an isolation level has been sent.
 *
 * Opened with the same DSN, username and password as another PDO, it runs on
 * the same persistent server session, so what it sends there is really
 * pending for the other one.
 */
final class BeginAndRollbackFailingPdo extends PDO
{
    private bool $levelSent = false;

    /**
     * @param  string       $statement SQL to run
     * @return int|false    Rows affected
     * @throws PDOException For a ROLLBACK after the isolation level went out
     */
    public function exec(string $statement): int|false
    {
        if (str_starts_with($statement, 'SET TRANSACTION')) {
            $this->levelSent = true;
        } elseif ($this->levelSent && str_starts_with($statement, 'ROLLBACK')) {
            throw new PDOException('rollback broken');
        }

        return parent::exec($statement);
    }

    /**
     * @return bool
     * @throws PDOException Always
     */
    public function beginTransaction(): bool
    {
        throw new PDOException('begin broken');
    }
}
