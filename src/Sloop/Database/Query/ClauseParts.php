<?php

declare(strict_types=1);

namespace Sloop\Database\Query;

use InvalidArgumentException;

/**
 * Checks the clause arrays every statement spec is built from.
 *
 * A spec is handed plain arrays and has to answer with lists of the right
 * element type, and the WHERE and ORDER BY clauses read the same whichever
 * statement carries them. The checking lives here so that both specs give the
 * same answer and the same message for the same wrong value. The arguments of
 * a function call are checked here for the same reason: a call selected as an
 * aggregate and a window both take them.
 *
 * @internal Part of the seam between a query builder and a Grammar.
 */
final class ClauseParts
{
    /**
     * Reindex the conditions as a list and reject anything that is not a WherePart.
     *
     * @param  array<int|string, mixed> $conditions WherePart instances
     * @return list<WherePart>          Parts of the WHERE clause as a list
     * @throws InvalidArgumentException When an element is not a WherePart
     */
    public static function toConditions(array $conditions): array
    {
        $comparisons = [];

        foreach (array_values($conditions) as $index => $condition) {
            if (!$condition instanceof WherePart) {
                throw new InvalidArgumentException(
                    'Conditions must be a WherePart, got ' . get_debug_type($condition) . ' at index ' . $index . '.',
                );
            }

            $comparisons[] = $condition;
        }

        return $comparisons;
    }

    /**
     * Reindex the joins as a list and reject anything that is not a Join.
     *
     * @param  array<int|string, mixed> $joins Join instances
     * @return list<Join>               Joins as a list
     * @throws InvalidArgumentException When an element is not a Join
     */
    public static function toJoins(array $joins): array
    {
        $joined = [];

        foreach (array_values($joins) as $index => $join) {
            if (!$join instanceof Join) {
                throw new InvalidArgumentException(
                    'Joins must be a Join, got ' . get_debug_type($join) . ' at index ' . $index . '.',
                );
            }

            $joined[] = $join;
        }

        return $joined;
    }

    /**
     * Reindex the assignments as a list and reject anything that is not an Assignment.
     *
     * The keys a builder collects assignments under name the columns, which is
     * how a second mention of one replaces the first. Only their order matters
     * by the time they arrive here, so they are dropped.
     *
     * @param  array<int|string, mixed> $assignments Assignment instances
     * @return list<Assignment>         Parts of the SET clause as a list
     * @throws InvalidArgumentException When an element is not an Assignment
     */
    public static function toAssignments(array $assignments): array
    {
        $writes = [];

        foreach (array_values($assignments) as $index => $assignment) {
            if (!$assignment instanceof Assignment) {
                throw new InvalidArgumentException(
                    'Assignments must be an Assignment, got ' . get_debug_type($assignment) . ' at index ' . $index . '.',
                );
            }

            $writes[] = $assignment;
        }

        return $writes;
    }

    /**
     * Reindex the arguments of a function call as a list and reject what cannot be written as one.
     *
     * A string names a column, an Expression is written as it stands, and a
     * scalar or null is bound; nothing else has a way into the SQL. Both a
     * call selected as an aggregate and a window read their arguments through
     * here, so either refuses the same value with the same message. The
     * position counts from the start of the list rather than naming the key,
     * because a key given by spreading into a factory carries no meaning.
     *
     * @param  array<int|string, mixed>                    $arguments Arguments as the caller gave them
     * @return list<string|Expression|int|float|bool|null> Arguments as a list
     * @throws InvalidArgumentException                    When an argument is neither a column name, an expression, nor a value
     */
    public static function toArguments(array $arguments): array
    {
        $list = [];

        foreach (array_values($arguments) as $index => $argument) {
            if (
                $argument !== null
                && !\is_string($argument)
                && !\is_int($argument)
                && !\is_float($argument)
                && !\is_bool($argument)
                && !$argument instanceof Expression
            ) {
                throw new InvalidArgumentException(
                    'An argument names a column, is an Expression, or is a value to bind, got '
                    . get_debug_type($argument) . ' at index ' . $index . '.',
                );
            }

            $list[] = $argument;
        }

        return $list;
    }

    /**
     * Reindex the orders as a list and reject anything that is not an Order.
     *
     * @param  array<int|string, mixed> $orders Order instances
     * @return list<Order>              Orders as a list
     * @throws InvalidArgumentException When an element is not an Order
     */
    public static function toOrders(array $orders): array
    {
        $sorts = [];

        foreach (array_values($orders) as $index => $order) {
            if (!$order instanceof Order) {
                throw new InvalidArgumentException(
                    'Orders must be an Order, got ' . get_debug_type($order) . ' at index ' . $index . '.',
                );
            }

            $sorts[] = $order;
        }

        return $sorts;
    }

    /**
     * Reindex the statements of a WITH clause as a list and reject anything else.
     *
     * Two statements of one clause may not share a name: the reference would
     * have no answer, and both servers refuse it rather than picking one. It is
     * checked here because a name is only ever a duplicate of another in the
     * same clause.
     *
     * @param  array<int|string, mixed>    $commonTables CommonTableExpression instances, in the order they are written
     * @return list<CommonTableExpression> Statements as a list
     * @throws InvalidArgumentException    When an element is not one, or two of them share a name
     */
    public static function toCommonTables(array $commonTables): array
    {
        $named = [];

        foreach (array_values($commonTables) as $index => $commonTable) {
            if (!$commonTable instanceof CommonTableExpression) {
                throw new InvalidArgumentException(
                    'A WITH clause holds CommonTableExpression instances, got '
                    . get_debug_type($commonTable) . ' at index ' . $index . '.',
                );
            }

            if (isset($named[$commonTable->name])) {
                throw new InvalidArgumentException(
                    'A WITH clause names each statement once, and ' . $commonTable->name
                    . ' is named twice.',
                );
            }

            $named[$commonTable->name] = $commonTable;
        }

        return array_values($named);
    }

    /**
     * Reindex references to columns as a list and reject anything that is not one.
     *
     * A clause naming columns takes either the name or an Expression standing
     * in for it, so that a term the grammar has no words for — a function call
     * over the column, say — can still be written where a column is expected.
     *
     * @param  string                   $noun    What the clause calls these, to name them in the message
     * @param  array<int|string, mixed> $columns Column names or Expressions
     * @return list<string|Expression>  References as a list
     * @throws InvalidArgumentException When an element is neither a string nor an Expression
     */
    public static function toColumnReferences(string $noun, array $columns): array
    {
        $references = [];

        foreach (array_values($columns) as $index => $column) {
            if (!\is_string($column) && !$column instanceof Expression) {
                throw new InvalidArgumentException(
                    $noun . ' must be a string or an Expression, got ' . get_debug_type($column)
                    . ' at index ' . $index . '.',
                );
            }

            $references[] = $column;
        }

        return $references;
    }

    /**
     * Reindex the column names as a list and reject anything that is not a string.
     *
     * @param  array<int|string, mixed> $columns Column names
     * @return list<string>             Column names as a list
     * @throws InvalidArgumentException When an element is not a string
     */
    public static function toColumnNames(array $columns): array
    {
        $names = [];

        foreach (array_values($columns) as $index => $column) {
            if (!\is_string($column)) {
                throw new InvalidArgumentException(
                    'Columns must be a string, got ' . get_debug_type($column) . ' at index ' . $index . '.',
                );
            }

            $names[] = $column;
        }

        return $names;
    }

    /**
     * Reindex the rows as lists of values and reject anything that cannot be written.
     *
     * Each row has to carry exactly one value per column, since the columns are
     * named once for the whole statement. A row of another length would either
     * leave a column unwritten or name a value with no column to put it in, and
     * the server would answer with a count that says nothing about which row
     * was wrong.
     *
     * @param  array<int|string, mixed>                          $rows        Rows, each a list of values
     * @param  int                                               $columnCount Values each row must carry
     * @return list<list<string|int|float|bool|Expression|null>> Rows as lists
     * @throws InvalidArgumentException                          When a row is not an array, holds a value that cannot be written, or is of another length
     */
    public static function toValueRows(array $rows, int $columnCount): array
    {
        $tuples = [];

        foreach (array_values($rows) as $index => $row) {
            if (!\is_array($row)) {
                throw new InvalidArgumentException(
                    'Rows must be an array of values, got ' . get_debug_type($row) . ' at index ' . $index . '.',
                );
            }

            $values = [];

            foreach ($row as $value) {
                if ($value !== null && !\is_scalar($value) && !$value instanceof Expression) {
                    throw new InvalidArgumentException(
                        'A value must be a scalar, null or an Expression, got '
                        . get_debug_type($value) . ' in the row at index ' . $index . '.',
                    );
                }

                $values[] = $value;
            }

            if (\count($values) !== $columnCount) {
                throw new InvalidArgumentException(
                    'Every row carries one value per column, so the row at index ' . $index . ' must hold '
                    . $columnCount . ', got ' . \count($values) . '.',
                );
            }

            $tuples[] = $values;
        }

        return $tuples;
    }

    /**
     * Refuse a row limit that is negative.
     *
     * @param  int|null                 $limit Maximum number of rows, or null for no limit
     * @return void
     * @throws InvalidArgumentException When the limit is negative
     */
    public static function requireLimitNotNegative(?int $limit): void
    {
        if ($limit !== null && $limit < 0) {
            throw new InvalidArgumentException('Limit must not be negative, got ' . $limit . '.');
        }
    }
}
