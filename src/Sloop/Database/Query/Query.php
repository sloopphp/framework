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
use Sloop\Database\Result;
use UnexpectedValueException;

/**
 * A statement under construction, and what every statement can do once built.
 *
 * Collecting and writing are kept apart: a builder records what the caller
 * asked for, and a Grammar turns that into text for one dialect. The Grammar
 * arrives from whatever started the statement rather than being created here,
 * so the same builder writes for another dialect by handing it a different one.
 *
 * @phpstan-sealed Builder
 */
abstract class Query
{
    /**
     * Bind a statement to the route it runs over and the grammar that writes it.
     *
     * The route rather than a connection, so that a pool decides between its
     * primary and a replica when the statement runs. Building the statement
     * and compiling it need no connection at all.
     *
     * @internal Called through the constructors of Select, Insert, Update and Delete.
     *
     * @param ConnectionRoute $route   Route asked for a connection when the statement runs
     * @param Grammar         $grammar Grammar that turns the collected parts into SQL
     */
    public function __construct(
        protected readonly ConnectionRoute $route,
        protected readonly Grammar $grammar,
    ) {
    }

    /**
     * Write this statement as SQL together with the values its placeholders need.
     *
     * @return CompiledSql
     * @throws LogicException           When the statement is refused: a Select when no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, or a statement nested in this one is refused for one of these; an Insert when no row was given; an Update when there is nothing to assign, a group of conditions or of ON conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, a join is paired with ORDER BY or LIMIT, an offset was set, the set of an IN test carries a limit, a nested statement names no table, left a group of conditions, of ON conditions or of HAVING conditions open, joins a table with no ON condition or under a name both servers are certain to refuse, has an offset without a limit, holds an IN test whose set carries a limit, is combined by union() with a lock, a sort or a WITH clause it cannot carry, or names in its WITH clause a statement that carries one of its own, or a window's RANGE frame has an offset without exactly one sort term; a Delete when a group of conditions was left open, an offset was set, the set of an IN test carries a limit, a nested statement names no table, left a group of conditions, of ON conditions or of HAVING conditions open, joins a table with no ON condition or under a name both servers are certain to refuse, has an offset without a limit, holds an IN test whose set carries a limit, is combined by union() with a lock, a sort or a WITH clause it cannot carry, or names in its WITH clause a statement that carries one of its own, or a window's RANGE frame has an offset without exactly one sort term
     * @throws InvalidArgumentException When an identifier is malformed, an aggregate in a Select, an Update or a Delete carries DISTINCT, a sort order or a separator it does not take, or a column an Insert overwrites is not being written
     */
    abstract public function compile(): CompiledSql;

    /**
     * Run this statement.
     *
     * A statement answers with the rows it read, with the number of rows it
     * changed, or with the id it gave a row it wrote, which is why these
     * shapes appear here; each kind of statement narrows the return type to
     * the shapes it produces.
     *
     * @return Result|int|string
     * @throws LogicException              When the statement is refused: a Select when no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, or a statement nested in this one is refused for one of these; an Insert when no row was given; an Update when there is nothing to assign, a group of conditions or of ON conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, a join is paired with ORDER BY or LIMIT, an offset was set, the set of an IN test carries a limit, a nested statement names no table, left a group of conditions, of ON conditions or of HAVING conditions open, joins a table with no ON condition or under a name both servers are certain to refuse, has an offset without a limit, holds an IN test whose set carries a limit, is combined by union() with a lock, a sort or a WITH clause it cannot carry, or names in its WITH clause a statement that carries one of its own, a window's RANGE frame has an offset without exactly one sort term, or the connection is in strict mode and nothing narrows the statement; a Delete when a group of conditions was left open, an offset was set, the set of an IN test carries a limit, a nested statement names no table, left a group of conditions, of ON conditions or of HAVING conditions open, joins a table with no ON condition or under a name both servers are certain to refuse, has an offset without a limit, holds an IN test whose set carries a limit, is combined by union() with a lock, a sort or a WITH clause it cannot carry, or names in its WITH clause a statement that carries one of its own, a window's RANGE frame has an offset without exactly one sort term, or the connection is in strict mode and nothing narrows the statement
     * @throws InvalidArgumentException    When an identifier is malformed, an aggregate in a Select, an Update or a Delete carries DISTINCT, a sort order or a separator it does not take, or a column an Insert overwrites is not being written
     * @throws DatabaseConfigException     When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException When the connection cannot be obtained
     * @throws DatabaseException           When the statement fails, an Insert with upsert() cannot read the server version, or a persistent connection carries a residual transaction that cannot be rolled back
     * @throws UnexpectedValueException    When the driver returns, to a Select, a value outside the types it contracts to
     */
    abstract public function execute(): Result|int|string;

    /**
     * The SQL of this statement, with the placeholders left in place.
     *
     * @return string
     * @throws LogicException           When the statement is refused: a Select when no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, or a statement nested in this one is refused for one of these; an Insert when no row was given; an Update when there is nothing to assign, a group of conditions or of ON conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, a join is paired with ORDER BY or LIMIT, an offset was set, the set of an IN test carries a limit, a nested statement names no table, left a group of conditions, of ON conditions or of HAVING conditions open, joins a table with no ON condition or under a name both servers are certain to refuse, has an offset without a limit, holds an IN test whose set carries a limit, is combined by union() with a lock, a sort or a WITH clause it cannot carry, or names in its WITH clause a statement that carries one of its own, or a window's RANGE frame has an offset without exactly one sort term; a Delete when a group of conditions was left open, an offset was set, the set of an IN test carries a limit, a nested statement names no table, left a group of conditions, of ON conditions or of HAVING conditions open, joins a table with no ON condition or under a name both servers are certain to refuse, has an offset without a limit, holds an IN test whose set carries a limit, is combined by union() with a lock, a sort or a WITH clause it cannot carry, or names in its WITH clause a statement that carries one of its own, or a window's RANGE frame has an offset without exactly one sort term
     * @throws InvalidArgumentException When an identifier is malformed, an aggregate in a Select, an Update or a Delete carries DISTINCT, a sort order or a separator it does not take, or a column an Insert overwrites is not being written
     */
    abstract public function toSql(): string;

    /**
     * The values for the placeholders of this statement, in placeholder order.
     *
     * @return list<scalar|null>
     * @throws LogicException           When the statement is refused: a Select when no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, or a statement nested in this one is refused for one of these; an Insert when no row was given; an Update when there is nothing to assign, a group of conditions or of ON conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, a join is paired with ORDER BY or LIMIT, an offset was set, the set of an IN test carries a limit, a nested statement names no table, left a group of conditions, of ON conditions or of HAVING conditions open, joins a table with no ON condition or under a name both servers are certain to refuse, has an offset without a limit, holds an IN test whose set carries a limit, is combined by union() with a lock, a sort or a WITH clause it cannot carry, or names in its WITH clause a statement that carries one of its own, or a window's RANGE frame has an offset without exactly one sort term; a Delete when a group of conditions was left open, an offset was set, the set of an IN test carries a limit, a nested statement names no table, left a group of conditions, of ON conditions or of HAVING conditions open, joins a table with no ON condition or under a name both servers are certain to refuse, has an offset without a limit, holds an IN test whose set carries a limit, is combined by union() with a lock, a sort or a WITH clause it cannot carry, or names in its WITH clause a statement that carries one of its own, or a window's RANGE frame has an offset without exactly one sort term
     * @throws InvalidArgumentException When an identifier is malformed, an aggregate in a Select, an Update or a Delete carries DISTINCT, a sort order or a separator it does not take, or a column an Insert overwrites is not being written
     */
    abstract public function toBindings(): array;

    /**
     * The SQL with the values written into it, for reading rather than running.
     *
     * What comes back never goes to the server: running it would skip the
     * prepared statement, which is the boundary that keeps a value from being
     * read as SQL. Use toSql() and toBindings() for anything but looking.
     *
     * A `?` inside a backtick-quoted name or a single-quoted string literal is
     * left as written, so a value is not written into it. When the marks found
     * outside those do not number the values, as happens when the SQL of an
     * Expression has an unclosed quote or a `?` in a double-quoted string,
     * every `?` in the text is taken in order instead, and the rendering stops
     * matching the statement from that point on. The
     * statement itself is unaffected, since it is the bindings and not this
     * text that reach the server.
     *
     * Quoting is the driver's, so this asks the route for a connection and
     * opens one if the pool has not connected yet. Which makes it the wrong
     * thing to call from the handler for a statement that just failed: if what
     * failed was obtaining the connection, nothing was cached, and this runs
     * the same lookup again and throws over the error being handled.
     *
     * @return string
     * @throws LogicException              When the statement is refused: a Select when no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, or a statement nested in this one is refused for one of these; an Insert when no row was given; an Update when there is nothing to assign, a group of conditions or of ON conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, a join is paired with ORDER BY or LIMIT, an offset was set, the set of an IN test carries a limit, a nested statement names no table, left a group of conditions, of ON conditions or of HAVING conditions open, joins a table with no ON condition or under a name both servers are certain to refuse, has an offset without a limit, holds an IN test whose set carries a limit, is combined by union() with a lock, a sort or a WITH clause it cannot carry, or names in its WITH clause a statement that carries one of its own, or a window's RANGE frame has an offset without exactly one sort term; a Delete when a group of conditions was left open, an offset was set, the set of an IN test carries a limit, a nested statement names no table, left a group of conditions, of ON conditions or of HAVING conditions open, joins a table with no ON condition or under a name both servers are certain to refuse, has an offset without a limit, holds an IN test whose set carries a limit, is combined by union() with a lock, a sort or a WITH clause it cannot carry, or names in its WITH clause a statement that carries one of its own, or a window's RANGE frame has an offset without exactly one sort term
     * @throws InvalidArgumentException    When an identifier is malformed, an aggregate in a Select, an Update or a Delete carries DISTINCT, a sort order or a separator it does not take, or a column an Insert overwrites is not being written
     * @throws RuntimeException            When the driver declines to quote a string
     * @throws DatabaseConfigException     When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException When the connection cannot be obtained
     * @throws DatabaseException           When a persistent connection carries a residual transaction that cannot be rolled back
     */
    public function toRawSql(): string
    {
        $compiled   = $this->compile();
        $connection = $this->route->connection();
        $offsets    = $this->grammar->placeholderOffsets($compiled->sql);

        if (\count($offsets) !== \count($compiled->bindings)) {
            $offsets = array_keys(str_split($compiled->sql), '?', true);
        }

        $rendered = '';
        $cursor   = 0;

        foreach ($offsets as $index => $offset) {
            $rendered .= substr($compiled->sql, $cursor, $offset - $cursor);
            $rendered .= \array_key_exists($index, $compiled->bindings)
                ? $connection->quoteLiteral($compiled->bindings[$index])
                : '?';
            $cursor    = $offset + 1;
        }

        return $rendered . substr($compiled->sql, $cursor);
    }
}
