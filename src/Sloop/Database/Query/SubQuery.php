<?php

declare(strict_types=1);

namespace Sloop\Database\Query;

use InvalidArgumentException;
use LogicException;

/**
 * A SELECT builder standing where a statement expects a set of values.
 *
 * The builder is held rather than compiled on the spot, so the statement that
 * runs is the one the builder describes when the outer statement is compiled.
 * A condition added to the inner builder after it was handed over is therefore
 * part of what runs, which is what a caller who still holds the builder would
 * expect.
 *
 * Wrapping it keeps a Grammar from having to know what a builder is: the
 * grammar asks for the SQL and the bindings, and this is what answers.
 */
final readonly class SubQuery
{
    /**
     * Hold the statement that stands as a set of values.
     *
     * @internal Built by the query builders; a Grammar subclass reads it.
     *
     * @param Select $query Statement whose rows make up the set
     */
    public function __construct(private Select $query)
    {
    }

    /**
     * Write the held statement as SQL together with the values it needs.
     *
     * @return CompiledSql              The statement and its bindings, the bindings in placeholder order
     * @throws LogicException           When the statement names no table, left a group of conditions, of ON conditions or of HAVING conditions open, joins a table with no ON condition or under a name both servers are certain to refuse, has an offset without a limit, holds an IN test whose set carries a limit, is combined by union() with a lock, a sort or a WITH clause it cannot carry, or names in its WITH clause a statement that carries one of its own, a statement nested in it is refused for one of these, or a window's RANGE frame has an offset without exactly one sort term
     * @throws InvalidArgumentException When an identifier is malformed, or an aggregate carries DISTINCT, a sort order or a separator it does not take
     */
    public function compile(): CompiledSql
    {
        return $this->query->compile();
    }
}
