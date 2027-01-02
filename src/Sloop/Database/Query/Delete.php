<?php

declare(strict_types=1);

namespace Sloop\Database\Query;

use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Sloop\Database\ConnectionRoute;
use Sloop\Database\Exception\DatabaseConfigException;
use Sloop\Database\Exception\DatabaseConnectionException;
use Sloop\Database\Exception\DatabaseException;

/**
 * A DELETE statement being built.
 *
 * Obtained from Connection::delete() to remove rows through one connection, or
 * from ConnectionManager::delete() to remove them through a pool's primary.
 * The table is named when the builder is made; the conditions that pick the
 * rows are added by chaining, as they are on a SELECT.
 *
 * ```php
 * $removed = $connection->delete('users')
 *     ->where('status', 'blocked')
 *     ->execute();
 * ```
 *
 * A statement with no conditions removes every row in the table. That is what
 * DELETE means and the builder writes it as asked, unless the pool sets
 * `strict_mode`, which refuses an unconditioned statement at the point it would
 * run. allowWithoutWhere() says that the whole table is what was meant.
 */
final class Delete extends BuilderWhere
{
    /**
     * Start a DELETE against the given table.
     *
     * @internal Called by Connection and ConnectionManager, which start statements.
     *
     * @param ConnectionRoute $route   Route asked for a connection when the statement runs
     * @param Grammar         $grammar Grammar that turns the collected parts into SQL
     * @param string          $from    Table to delete from, optionally schema qualified
     */
    public function __construct(ConnectionRoute $route, Grammar $grammar, private readonly string $from)
    {
        parent::__construct($route, $grammar);
    }

    /**
     * Say that this statement is meant to address every row.
     *
     * Only has an effect where the connection runs in strict mode, which
     * otherwise refuses a DELETE carrying no WHERE clause. Saying it on a
     * statement that is narrowed anyway changes nothing.
     *
     * The opt-out is per statement rather than per connection so that a batch
     * job can name itself as one without the setting being lifted for
     * everything else running over the same pool.
     *
     * @return static This builder
     */
    public function allowWithoutWhere(): static
    {
        $this->allowWithoutWhere = true;

        return $this;
    }

    /**
     * Write this statement as SQL together with the values its placeholders need.
     *
     * @return CompiledSql
     * @throws LogicException           When a group of conditions was left open, an offset was set, the set of an IN test carries a limit, a nested statement names no table, left a group of conditions, of ON conditions or of HAVING conditions open, joins a table with no ON condition or under a name both servers are certain to refuse, has an offset without a limit, holds an IN test whose set carries a limit, is combined by union() with a lock, a sort or a WITH clause it cannot carry, or names in its WITH clause a statement that carries one of its own, or a window's RANGE frame has an offset without exactly one sort term
     * @throws InvalidArgumentException When an identifier is malformed, or an aggregate carries DISTINCT, a sort order or a separator it does not take
     */
    public function compile(): CompiledSql
    {
        $this->requireGroupsClosed();
        $this->requireMembershipSetsUnlimited();

        if ($this->offset !== null) {
            throw new LogicException(
                'A DELETE takes no offset: MySQL orders the rows and removes the first LIMIT of them,'
                    . ' with nothing to skip past. Narrow the statement with where() instead.',
            );
        }

        return $this->grammar->compileDelete(new DeleteSpec(
            from:       $this->from,
            conditions: $this->conditions,
            orders:     $this->orders,
            limit:      $this->limit,
        ));
    }

    /**
     * The SQL of this statement, with the placeholders left in place.
     *
     * @return string
     * @throws LogicException           When a group of conditions was left open, an offset was set, the set of an IN test carries a limit, a nested statement names no table, left a group of conditions, of ON conditions or of HAVING conditions open, joins a table with no ON condition or under a name both servers are certain to refuse, has an offset without a limit, holds an IN test whose set carries a limit, is combined by union() with a lock, a sort or a WITH clause it cannot carry, or names in its WITH clause a statement that carries one of its own, or a window's RANGE frame has an offset without exactly one sort term
     * @throws InvalidArgumentException When an identifier is malformed, or an aggregate carries DISTINCT, a sort order or a separator it does not take
     */
    public function toSql(): string
    {
        return $this->compile()->sql;
    }

    /**
     * The values for the placeholders of this statement, in placeholder order.
     *
     * @return list<scalar|null>
     * @throws LogicException           When a group of conditions was left open, an offset was set, the set of an IN test carries a limit, a nested statement names no table, left a group of conditions, of ON conditions or of HAVING conditions open, joins a table with no ON condition or under a name both servers are certain to refuse, has an offset without a limit, holds an IN test whose set carries a limit, is combined by union() with a lock, a sort or a WITH clause it cannot carry, or names in its WITH clause a statement that carries one of its own, or a window's RANGE frame has an offset without exactly one sort term
     * @throws InvalidArgumentException When an identifier is malformed, or an aggregate carries DISTINCT, a sort order or a separator it does not take
     */
    public function toBindings(): array
    {
        return $this->compile()->bindings;
    }

    /**
     * The SQL with the values written into it, for reading rather than running.
     *
     * Query::toRawSql() describes how the values are written in and why
     * this opens a connection; this declaration lists what this statement
     * refuses.
     *
     * @return string
     * @throws LogicException              When a group of conditions was left open, an offset was set, the set of an IN test carries a limit, a nested statement names no table, left a group of conditions, of ON conditions or of HAVING conditions open, joins a table with no ON condition or under a name both servers are certain to refuse, has an offset without a limit, holds an IN test whose set carries a limit, is combined by union() with a lock, a sort or a WITH clause it cannot carry, or names in its WITH clause a statement that carries one of its own, or a window's RANGE frame has an offset without exactly one sort term
     * @throws InvalidArgumentException    When an identifier is malformed, or an aggregate carries DISTINCT, a sort order or a separator it does not take
     * @throws RuntimeException            When the driver declines to quote a string
     * @throws DatabaseConfigException     When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException When the connection cannot be obtained
     * @throws DatabaseException           When a persistent connection carries a residual transaction that cannot be rolled back
     */
    public function toRawSql(): string
    {
        return parent::toRawSql();
    }

    /**
     * Run this statement and return how many rows it removed.
     *
     * The connection is asked for here rather than when the builder was made,
     * so where this runs is whatever the route answers now.
     *
     * @return int                         Rows removed
     * @throws LogicException              When a group of conditions was left open, an offset was set, the set of an IN test carries a limit, a nested statement names no table, left a group of conditions, of ON conditions or of HAVING conditions open, joins a table with no ON condition or under a name both servers are certain to refuse, has an offset without a limit, holds an IN test whose set carries a limit, is combined by union() with a lock, a sort or a WITH clause it cannot carry, or names in its WITH clause a statement that carries one of its own, a window's RANGE frame has an offset without exactly one sort term, or the connection is in strict mode and nothing narrows the statement
     * @throws InvalidArgumentException    When an identifier is malformed, or an aggregate carries DISTINCT, a sort order or a separator it does not take
     * @throws DatabaseConfigException     When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException When the connection cannot be obtained
     * @throws DatabaseException           When the statement fails, or a persistent connection carries a residual transaction that cannot be rolled back
     */
    public function execute(): int
    {
        $compiled   = $this->compile();
        $connection = $this->route->connection();

        $this->requireWhereUnderStrictMode($connection, 'DELETE');

        return $connection->statement($compiled->sql, $compiled->bindings);
    }
}
