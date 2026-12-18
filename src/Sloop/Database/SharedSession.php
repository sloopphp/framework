<?php

declare(strict_types=1);

namespace Sloop\Database;

/**
 * What the Connections of one ConnectionManager that reach the same persistent server session know in common.
 *
 * A persistent PDO handle is keyed by DSN, username and password, so the
 * primary and a replica that inherits the primary's settings run on one
 * server session. A Connection that cannot drop the isolation level a failed
 * BEGIN left pending says so here, and the others drop it before their next
 * statement instead of reading under it.
 *
 * @internal Built by ConnectionManager.
 */
final class SharedSession
{
    /**
     * Whether a ROLLBACK that was meant to drop a pending isolation level has failed, and none has worked since.
     *
     * @var bool
     */
    public bool $levelNotDropped = false;
}
