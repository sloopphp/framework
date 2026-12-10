<?php

declare(strict_types=1);

namespace Sloop\Database\Query;

use InvalidArgumentException;

/**
 * One join and the conditions that pair its rows with the ones already there.
 *
 * The conditions are held in the same shape as a WHERE clause — comparisons and
 * the parentheses grouping them, each recording how it joins to the one before
 * it — so that a grammar writes an ON clause the way it writes a WHERE, and the
 * two cannot drift apart in how they read `a OR b AND c`.
 *
 * A join is immutable: a builder that adds a condition puts a new one in the
 * place of the old. That keeps a statement spec independent of the builder it
 * came from, so a builder used again after compiling cannot change a statement
 * already handed over.
 */
final readonly class Join
{
    /**
     * Parts of the ON clause, in the order they were added.
     *
     * @var list<WherePart>
     */
    public array $conditions;

    /**
     * Describe one join.
     *
     * @internal Built by the query builders; a Grammar subclass reads it.
     *
     * @param  JoinType                 $type       Which rows to keep when the conditions find no match
     * @param  string                   $table      Table to join, optionally schema qualified
     * @param  array<int|string, mixed> $conditions WherePart instances for the ON clause
     * @param  string|null              $alias      Name to refer to the joined rows by, or null to refer to them by the table name
     * @throws InvalidArgumentException When a condition is not a WherePart, or the alias is not a single name
     */
    public function __construct(
        public JoinType $type,
        public string $table,
        array $conditions = [],
        public ?string $alias = null,
    ) {
        $this->conditions = ClauseParts::toConditions($conditions);

        if ($alias !== null && \count(IdentifierQuoter::split($alias)) !== 1) {
            throw new InvalidArgumentException(
                'An alias is one name, so it cannot be qualified, got ' . $alias . '.',
            );
        }
    }

    /**
     * The name the statement refers to the joined rows by.
     *
     * @return string The alias when one was given, otherwise the table name as written
     */
    public function name(): string
    {
        return $this->alias ?? $this->table;
    }

    /**
     * Return this join with one more part on its ON clause.
     *
     * @internal Called by the query builders as they collect the ON clause.
     *
     * @param  WherePart $part Part to add
     * @return self      A join carrying the parts of this one and the new part
     */
    public function with(WherePart $part): self
    {
        return new self($this->type, $this->table, [...$this->conditions, $part], $this->alias);
    }

    /**
     * Whether the ON clause holds anything the server would read as a condition.
     *
     * Parentheses on their own do not count: a group that was opened and closed
     * without a comparison inside it compiles to nothing, so a join carrying
     * only those pairs every row with every other just as one with no ON clause
     * at all does.
     *
     * @return bool Whether at least one condition would reach the server
     */
    public function hasCondition(): bool
    {
        foreach ($this->conditions as $part) {
            if (!$part instanceof GroupBoundary) {
                return true;
            }
        }

        return false;
    }
}
