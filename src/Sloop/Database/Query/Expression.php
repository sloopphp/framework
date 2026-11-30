<?php

declare(strict_types=1);

namespace Sloop\Database\Query;

use InvalidArgumentException;

/**
 * A raw SQL fragment with its own bindings.
 *
 * Anywhere a query builder accepts a value it also accepts an Expression, and
 * the SQL is embedded verbatim instead of being quoted as an identifier or sent
 * as a bound value. The table prefix is never applied to an Expression, so any
 * table name inside one has to be written out in full.
 *
 * The static factories cover the MySQL functions that are awkward to write by
 * hand. They quote the column they are given and bind the values, so only the
 * SQL text passed to `of()` is taken as-is.
 *
 * Columns are quoted by IdentifierQuoter, the same way a query builder quotes
 * the ones it is given. That quoting does not carry the table prefix, which is
 * why `column()` and the window factories — `over()`, `fn()` and the ones
 * named after a function — are the exceptions here: they return a type that
 * holds its columns unresolved, and a Grammar resolves them when the statement
 * is compiled, so they reach the prefix the way any other column reference
 * does.
 */
final readonly class Expression
{
    /**
     * @param string            $sql      Raw SQL fragment, embedded verbatim
     * @param list<scalar|null> $bindings Values for the placeholders in $sql, in order
     */
    private function __construct(
        private string $sql,
        private array $bindings,
    ) {
    }

    /**
     * Create an expression from raw SQL.
     *
     * The SQL is never parsed or rewritten, so anything interpolated into it is
     * the caller's responsibility. Use placeholders and $bindings for values
     * that come from outside the application.
     *
     * @param  string                   $sql      Raw SQL fragment, embedded verbatim
     * @param  array<int|string, mixed> $bindings Values for the placeholders in $sql, in order
     * @return self                     Expression carrying the SQL and its bindings
     * @throws InvalidArgumentException When $bindings is not a list, or holds a value PDO cannot bind
     */
    public static function of(string $sql, array $bindings = []): self
    {
        if (!array_is_list($bindings)) {
            throw new InvalidArgumentException(
                'Bindings must be a list, so that their order matches the placeholders in the SQL.',
            );
        }

        return new self($sql, self::toBindings($bindings, 'Bindings'));
    }

    /**
     * Build `FIELD(column, ...)`, which returns the position of the column value in $values.
     *
     * Useful for ordering by a hand-written sequence of states, or for turning a
     * column value into an index. Values not listed give position 0.
     *
     * @param  string                   $column Column name, optionally qualified ('users.status')
     * @param  array<int|string, mixed> $values Candidate values, in the order that defines the positions
     * @return self                     Expression for the FIELD() call
     * @throws InvalidArgumentException When $column has an empty segment, $values is empty, or a value cannot be bound
     */
    public static function field(string $column, array $values): self
    {
        if ($values === []) {
            throw new InvalidArgumentException('FIELD() requires at least one value.');
        }

        $bindings = self::toBindings($values, 'Values');

        return new self(
            'FIELD(' . IdentifierQuoter::quote($column) . ', ' . self::placeholders(\count($bindings)) . ')',
            $bindings,
        );
    }

    /**
     * Build `ELT(n, ...)`, which returns the nth value of $values.
     *
     * $position may be an expression, which is how this pairs with `field()`:
     * one maps a column value to a position, the other picks the value at that
     * position. Positions are 1-based; out-of-range gives NULL.
     *
     * @param  int|self                 $position 1-based position, or an expression producing one
     * @param  array<int|string, mixed> $values   Values to pick from, in position order
     * @return self                     Expression for the ELT() call
     * @throws InvalidArgumentException When $values is empty, or a value cannot be bound
     */
    public static function elt(int|self $position, array $values): self
    {
        if ($values === []) {
            throw new InvalidArgumentException('ELT() requires at least one value.');
        }

        $bindings         = self::toBindings($values, 'Values');
        $positionSql      = $position instanceof self ? $position->sql : (string) $position;
        $positionBindings = $position instanceof self ? $position->bindings : [];

        return new self(
            'ELT(' . $positionSql . ', ' . self::placeholders(\count($bindings)) . ')',
            array_merge($positionBindings, $bindings),
        );
    }

    /**
     * Name a column where a value would otherwise stand.
     *
     * A comparison binds its right-hand side, and an assignment binds what it
     * writes, so a column standing there has to say that it is one. What comes
     * back is quoted when the statement is compiled and carries the table
     * prefix, which is what separates it from naming the same column through
     * `of()`: there the text stands as written and neither applies.
     *
     * The other side of a comparison, and the column an assignment writes, are
     * named as plain strings the way they always are. This is only for the
     * side that would otherwise hold a value.
     *
     * @param  string                   $name Column name, optionally qualified ('users.id')
     * @return ColumnName               The name, left for a Grammar to quote
     * @throws InvalidArgumentException When a segment of the name is empty
     */
    public static function column(string $name): ColumnName
    {
        return new ColumnName($name);
    }

    /**
     * Build a window function call, such as `ROW_NUMBER() OVER (PARTITION BY ...)`.
     *
     * Everything here is named rather than written as SQL, so a Grammar quotes
     * the columns and reaches them with the table prefix. That is the
     * difference from writing the same call through `of()`, where the text is
     * embedded as it stands and both are the caller's problem.
     *
     * Arguments tell columns from values apart by type: a string names a
     * column, an Expression is written as it stands, a scalar or null is
     * bound, and anything else is refused. `$orders` takes a column name for
     * each term, with a direction where a string key gives one —
     * `['score' => 'DESC', 'id']` sorts by score descending and then by id
     * ascending. An Expression stands as a term of its own and carries no
     * direction, since its SQL already says how it sorts. A direction written
     * anywhere but as the value under its own column is refused, since it
     * would otherwise sort by a column of that name; a column whose name is
     * written in digits therefore takes its direction as an Expression, PHP
     * reading such a key as an integer.
     *
     * Unlike the other factories here this returns a WindowExpression, since
     * what it describes is resolved when the statement is compiled rather than
     * held as finished SQL. The name to read the result under is given where it
     * is selected, as `[$window, $name]`.
     *
     * @param  string                   $function   Name of the window function, in any case
     * @param  array<int|string, mixed> $arguments  Arguments of the call, in written order
     * @param  array<int|string, mixed> $partitions Columns to divide the rows by before the function runs
     * @param  array<int|string, mixed> $orders     Sort terms within a partition, as column or column => direction
     * @return WindowExpression         The call, with its columns left for a Grammar to quote
     * @throws InvalidArgumentException When the function name is empty, an element cannot stand where it is, or a direction names none
     */
    public static function over(
        string $function,
        array $arguments = [],
        array $partitions = [],
        array $orders = [],
    ): WindowExpression {
        return new WindowExpression($function, $arguments, $partitions, self::toOrders($orders));
    }

    /**
     * Build `` `column` + n ``, so the column is read and written in one statement.
     *
     * Unlike a read-then-write in PHP, this cannot lose a concurrent update.
     * A negative $by is kept as written, which MySQL reads as a subtraction.
     *
     * @param  string                   $column Column name, optionally qualified ('users.score')
     * @param  int                      $by     Amount to add
     * @return self                     Expression for the addition
     * @throws InvalidArgumentException When $column has an empty segment
     */
    public static function increment(string $column, int $by = 1): self
    {
        return new self(IdentifierQuoter::quote($column) . ' + ' . $by, []);
    }

    /**
     * Build `` `column` - n ``, so the column is read and written in one statement.
     *
     * The counterpart of `increment()`; see there for why this is not a
     * read-then-write. A negative $by is kept as written, which MySQL reads as
     * an addition.
     *
     * @param  string                   $column Column name, optionally qualified ('users.stock')
     * @param  int                      $by     Amount to subtract
     * @return self                     Expression for the subtraction
     * @throws InvalidArgumentException When $column has an empty segment
     */
    public static function decrement(string $column, int $by = 1): self
    {
        return new self(IdentifierQuoter::quote($column) . ' - ' . $by, []);
    }

    /**
     * Name any window function this grammar writes, with the arguments it takes.
     *
     * The named factories below cover the calls MySQL and MariaDB document. This
     * is the way to reach one a subclass added by overriding
     * `Grammar::windowFunctions()` or `Grammar::aggregateFunctions()`, and the
     * way to write a call whose arguments this class gives no shape for.
     *
     * Arguments tell columns from values apart by type: a string names a column
     * and is quoted, an Expression is written as it stands, and a scalar or
     * null is bound.
     *
     * @param  string                          $function     Name of the function, in any case
     * @param  string|self|int|float|bool|null ...$arguments Arguments of the call, in written order
     * @return FunctionCall                    The call, to select as an aggregate or give a window with over()
     * @throws InvalidArgumentException        When the function name is empty
     */
    public static function fn(string $function, string|self|int|float|bool|null ...$arguments): FunctionCall
    {
        return new FunctionCall($function, $arguments);
    }

    /**
     * Position of the current row within its partition, counting from one.
     *
     * @return FunctionCall The call, awaiting the window it runs over
     */
    public static function rowNumber(): FunctionCall
    {
        return new FunctionCall('ROW_NUMBER');
    }

    /**
     * Rank of the current row within its partition, leaving gaps after a tie.
     *
     * @return FunctionCall The call, awaiting the window it runs over
     */
    public static function rank(): FunctionCall
    {
        return new FunctionCall('RANK');
    }

    /**
     * Rank of the current row within its partition, leaving no gaps after a tie.
     *
     * @return FunctionCall The call, awaiting the window it runs over
     */
    public static function denseRank(): FunctionCall
    {
        return new FunctionCall('DENSE_RANK');
    }

    /**
     * Rank of the current row as a fraction between 0 and 1.
     *
     * @return FunctionCall The call, awaiting the window it runs over
     */
    public static function percentRank(): FunctionCall
    {
        return new FunctionCall('PERCENT_RANK');
    }

    /**
     * Fraction of the rows of the partition at or before the current one.
     *
     * @return FunctionCall The call, awaiting the window it runs over
     */
    public static function cumeDist(): FunctionCall
    {
        return new FunctionCall('CUME_DIST');
    }

    /**
     * Number of the bucket the current row falls in, dividing the partition into $buckets of them.
     *
     * The bucket count is bound rather than written into the SQL, so it may come
     * from outside the application.
     *
     * @param  int          $buckets Number of buckets to divide each partition into
     * @return FunctionCall The call, awaiting the window it runs over
     */
    public static function ntile(int $buckets): FunctionCall
    {
        return new FunctionCall('NTILE', [$buckets]);
    }

    /**
     * Value of the column in the row $offset rows before the current one.
     *
     * The call is written as far as it reaches: the column alone, then the
     * offset, then the default. SQL takes its arguments by position, so naming
     * a default without an offset writes the offset as well — the default 1 is
     * the one the server would have used anyway. Passing null explicitly
     * writes it too, rather than silently dropping what the caller wrote.
     *
     * MariaDB has no third parameter here and refuses the call with 1064 when
     * one is written, so a statement that needs a default fails there instead
     * of running with the default left off.
     *
     * @param  string|self                     $column  Column to read, or an expression producing the value
     * @param  int                             $offset  How many rows away to read, written when an offset or a default is given
     * @param  string|self|int|float|bool|null $default Value to read where there is no such row; a string names a column, so a literal goes in as an Expression
     * @return FunctionCall                    The call, awaiting the window it runs over
     */
    public static function lag(string|self $column, int $offset = 1, string|self|int|float|bool|null $default = null): FunctionCall
    {
        $arguments = [$column];

        if (\func_num_args() > 1) {
            $arguments[] = $offset;
        }

        if (\func_num_args() > 2) {
            $arguments[] = $default;
        }

        return new FunctionCall('LAG', $arguments);
    }

    /**
     * Value of the column in the row $offset rows after the current one.
     *
     * The call is written as far as it reaches: the column alone, then the
     * offset, then the default. SQL takes its arguments by position, so naming
     * a default without an offset writes the offset as well — the default 1 is
     * the one the server would have used anyway. Passing null explicitly
     * writes it too, rather than silently dropping what the caller wrote.
     *
     * MariaDB has no third parameter here and refuses the call with 1064 when
     * one is written, so a statement that needs a default fails there instead
     * of running with the default left off.
     *
     * @param  string|self                     $column  Column to read, or an expression producing the value
     * @param  int                             $offset  How many rows away to read, written when an offset or a default is given
     * @param  string|self|int|float|bool|null $default Value to read where there is no such row; a string names a column, so a literal goes in as an Expression
     * @return FunctionCall                    The call, awaiting the window it runs over
     */
    public static function lead(string|self $column, int $offset = 1, string|self|int|float|bool|null $default = null): FunctionCall
    {
        $arguments = [$column];

        if (\func_num_args() > 1) {
            $arguments[] = $offset;
        }

        if (\func_num_args() > 2) {
            $arguments[] = $default;
        }

        return new FunctionCall('LEAD', $arguments);
    }

    /**
     * Value of the column in the first row of the window.
     *
     * @param  string|self  $column Column to read, or an expression producing the value
     * @return FunctionCall The call, awaiting the window it runs over
     */
    public static function firstValue(string|self $column): FunctionCall
    {
        return new FunctionCall('FIRST_VALUE', [$column]);
    }

    /**
     * Value of the column in the last row of the window.
     *
     * @param  string|self  $column Column to read, or an expression producing the value
     * @return FunctionCall The call, awaiting the window it runs over
     */
    public static function lastValue(string|self $column): FunctionCall
    {
        return new FunctionCall('LAST_VALUE', [$column]);
    }

    /**
     * Value of the column in the $position-th row of the window, counting from one.
     *
     * The position is bound rather than written into the SQL.
     *
     * @param  string|self  $column   Column to read, or an expression producing the value
     * @param  int          $position Which row of the window to read, counting from one
     * @return FunctionCall The call, awaiting the window it runs over
     */
    public static function nthValue(string|self $column, int $position): FunctionCall
    {
        return new FunctionCall('NTH_VALUE', [$column, $position]);
    }

    /**
     * Number of rows it reads, or of those where the column is not null.
     *
     * Counting rows is the default, written as `COUNT(*)`; naming a column counts
     * the rows where it holds a value. With $distinct it counts the distinct
     * values instead, which needs a column: `COUNT(DISTINCT *)` is refused.
     *
     * @param  string|self              $column   Column to count the values of, or '*' to count rows
     * @param  bool                     $distinct Whether to count each distinct value once; the call then takes no window
     * @return FunctionCall             The call, to select as an aggregate or give a window with over()
     * @throws InvalidArgumentException When $distinct is given with '*' or 'table.*'
     */
    public static function count(string|self $column = '*', bool $distinct = false): FunctionCall
    {
        return new FunctionCall('COUNT', [$column], $distinct);
    }

    /**
     * Sum of the column over the rows it reads.
     *
     * @param  string|self              $column   Column to read, or an expression producing the value
     * @param  bool                     $distinct Whether to read each distinct value once; the call then takes no window
     * @return FunctionCall             The call, to select as an aggregate or give a window with over()
     * @throws InvalidArgumentException When $distinct is given with '*' or 'table.*'
     */
    public static function sum(string|self $column, bool $distinct = false): FunctionCall
    {
        return new FunctionCall('SUM', [$column], $distinct);
    }

    /**
     * Average of the column over the rows it reads.
     *
     * @param  string|self              $column   Column to read, or an expression producing the value
     * @param  bool                     $distinct Whether to read each distinct value once; the call then takes no window
     * @return FunctionCall             The call, to select as an aggregate or give a window with over()
     * @throws InvalidArgumentException When $distinct is given with '*' or 'table.*'
     */
    public static function avg(string|self $column, bool $distinct = false): FunctionCall
    {
        return new FunctionCall('AVG', [$column], $distinct);
    }

    /**
     * Largest value of the column over the rows it reads.
     *
     * @param  string|self              $column   Column to read, or an expression producing the value
     * @param  bool                     $distinct Whether to read each distinct value once; the call then takes no window
     * @return FunctionCall             The call, to select as an aggregate or give a window with over()
     * @throws InvalidArgumentException When $distinct is given with '*' or 'table.*'
     */
    public static function max(string|self $column, bool $distinct = false): FunctionCall
    {
        return new FunctionCall('MAX', [$column], $distinct);
    }

    /**
     * Smallest value of the column over the rows it reads.
     *
     * @param  string|self              $column   Column to read, or an expression producing the value
     * @param  bool                     $distinct Whether to read each distinct value once; the call then takes no window
     * @return FunctionCall             The call, to select as an aggregate or give a window with over()
     * @throws InvalidArgumentException When $distinct is given with '*' or 'table.*'
     */
    public static function min(string|self $column, bool $distinct = false): FunctionCall
    {
        return new FunctionCall('MIN', [$column], $distinct);
    }

    /**
     * Population standard deviation of the column over the rows it reads.
     *
     * @param  string|self  $column Column to read, or an expression producing the value
     * @return FunctionCall The call, to select as an aggregate or give a window with over()
     */
    public static function std(string|self $column): FunctionCall
    {
        return new FunctionCall('STD', [$column]);
    }

    /**
     * Population standard deviation of the column over the rows it reads; a synonym of STD.
     *
     * @param  string|self  $column Column to read, or an expression producing the value
     * @return FunctionCall The call, to select as an aggregate or give a window with over()
     */
    public static function stddev(string|self $column): FunctionCall
    {
        return new FunctionCall('STDDEV', [$column]);
    }

    /**
     * Population standard deviation of the column over the rows it reads.
     *
     * @param  string|self  $column Column to read, or an expression producing the value
     * @return FunctionCall The call, to select as an aggregate or give a window with over()
     */
    public static function stddevPop(string|self $column): FunctionCall
    {
        return new FunctionCall('STDDEV_POP', [$column]);
    }

    /**
     * Sample standard deviation of the column over the rows it reads.
     *
     * @param  string|self  $column Column to read, or an expression producing the value
     * @return FunctionCall The call, to select as an aggregate or give a window with over()
     */
    public static function stddevSamp(string|self $column): FunctionCall
    {
        return new FunctionCall('STDDEV_SAMP', [$column]);
    }

    /**
     * Population variance of the column over the rows it reads.
     *
     * @param  string|self  $column Column to read, or an expression producing the value
     * @return FunctionCall The call, to select as an aggregate or give a window with over()
     */
    public static function varPop(string|self $column): FunctionCall
    {
        return new FunctionCall('VAR_POP', [$column]);
    }

    /**
     * Sample variance of the column over the rows it reads.
     *
     * @param  string|self  $column Column to read, or an expression producing the value
     * @return FunctionCall The call, to select as an aggregate or give a window with over()
     */
    public static function varSamp(string|self $column): FunctionCall
    {
        return new FunctionCall('VAR_SAMP', [$column]);
    }

    /**
     * Population variance of the column over the rows it reads; a synonym of VAR_POP.
     *
     * @param  string|self  $column Column to read, or an expression producing the value
     * @return FunctionCall The call, to select as an aggregate or give a window with over()
     */
    public static function variance(string|self $column): FunctionCall
    {
        return new FunctionCall('VARIANCE', [$column]);
    }

    /**
     * Bitwise AND of the column over the rows it reads.
     *
     * @param  string|self  $column Column to read, or an expression producing the value
     * @return FunctionCall The call, to select as an aggregate or give a window with over()
     */
    public static function bitAnd(string|self $column): FunctionCall
    {
        return new FunctionCall('BIT_AND', [$column]);
    }

    /**
     * Bitwise OR of the column over the rows it reads.
     *
     * @param  string|self  $column Column to read, or an expression producing the value
     * @return FunctionCall The call, to select as an aggregate or give a window with over()
     */
    public static function bitOr(string|self $column): FunctionCall
    {
        return new FunctionCall('BIT_OR', [$column]);
    }

    /**
     * Bitwise XOR of the column over the rows it reads.
     *
     * @param  string|self  $column Column to read, or an expression producing the value
     * @return FunctionCall The call, to select as an aggregate or give a window with over()
     */
    public static function bitXor(string|self $column): FunctionCall
    {
        return new FunctionCall('BIT_XOR', [$column]);
    }

    /**
     * Values of the column joined into one string, as an aggregate.
     *
     * Without $orders the values come in no particular order, and without
     * $separator they are joined with commas. GROUP_CONCAT() takes no window on
     * either server, so this is for the select list only; over() on it is
     * refused.
     *
     * $orders is read the way the sort terms of a window are: a column name for
     * each term, with a direction where a string key gives one, or an
     * Expression standing as a term of its own. The separator is written into
     * the SQL as a quoted literal rather than bound, since neither server takes
     * a placeholder there; it is converted to the column's charset the way a
     * value is. A backslash in it is refused, since the session's SQL mode
     * decides whether a literal reads it as an escape.
     *
     * @param  string|self              $column    Column to read, or an expression producing the value
     * @param  bool                     $distinct  Whether to join each distinct value once
     * @param  array<int|string, mixed> $orders    Sort terms the values are joined in, as column or column => direction
     * @param  string|null              $separator Text joining the values, or null for the servers' comma
     * @return FunctionCall             The call, to select as an aggregate
     * @throws InvalidArgumentException When a sort term cannot stand where it is, a direction names none, $distinct is given with '*' or 'table.*', or $separator holds a backslash
     */
    public static function groupConcat(
        string|self $column,
        bool $distinct = false,
        array $orders = [],
        ?string $separator = null,
    ): FunctionCall {
        return new FunctionCall('GROUP_CONCAT', [$column], $distinct, self::toOrders($orders), $separator);
    }

    /**
     * Values of the column over the rows it reads, as a JSON array.
     *
     * @param  string|self  $column Column to read, or an expression producing the value
     * @return FunctionCall The call, to select as an aggregate or give a window with over()
     */
    public static function jsonArrayAgg(string|self $column): FunctionCall
    {
        return new FunctionCall('JSON_ARRAYAGG', [$column]);
    }

    /**
     * Keys and values of the two columns over the rows it reads, as a JSON object.
     *
     * @param  string|self  $key   Column holding the keys of the object
     * @param  string|self  $value Column holding the values of the object
     * @return FunctionCall The call, to select as an aggregate or give a window with over()
     */
    public static function jsonObjectAgg(string|self $key, string|self $value): FunctionCall
    {
        return new FunctionCall('JSON_OBJECTAGG', [$key, $value]);
    }

    /**
     * The raw SQL fragment.
     *
     * @return string SQL to embed verbatim
     */
    public function sql(): string
    {
        return $this->sql;
    }

    /**
     * The values for the placeholders in the SQL fragment.
     *
     * @return list<scalar|null> Bindings in placeholder order
     */
    public function bindings(): array
    {
        return $this->bindings;
    }

    /**
     * Read the sort terms of a window as the Order instances a Grammar reads.
     *
     * A string key names the column and the value gives its direction; an
     * integer key means the value is the column and it sorts ascending, or an
     * Expression whose SQL already carries one. That lets the common case stay
     * a plain list of names while a term that needs DESC says so next to the
     * column it applies to.
     *
     * @param  array<int|string, mixed> $orders Sort terms as the caller gave them
     * @return list<Order>              Sort terms in written order
     * @throws InvalidArgumentException When a column is not a name or an expression, or a direction names none
     */
    private static function toOrders(array $orders): array
    {
        $list = [];

        foreach ($orders as $key => $value) {
            if (\is_string($key)) {
                if (!\is_string($value)) {
                    throw new InvalidArgumentException(
                        'A sort direction is written as a string, got ' . get_debug_type($value)
                        . ' for ' . $key . '.',
                    );
                }

                $list[] = new Order($key, Direction::fromKeyword($value));

                continue;
            }

            if (!\is_string($value) && !$value instanceof self) {
                // Counted from the start of the list rather than reported under
                // the key it was given, because the keys here are what tells a
                // column from a column-and-direction: an integer one carries no
                // meaning of its own and would send the reader looking for a
                // position that is not the one they wrote.
                throw new InvalidArgumentException(
                    'A sort term names a column or is an Expression, got '
                    . get_debug_type($value) . ' at index ' . \count($list) . '.',
                );
            }

            // Reaching here means a direction was written where the column
            // goes, which happens three ways: as the value under a numeric
            // string key, which PHP turns into an integer one; as the value
            // after the column in a flat list; or on its own. None of them
            // sorts the way it reads -- all three would sort by a column named
            // ASC or DESC -- so the term says so instead.
            if (\is_string($value) && Direction::tryFrom(strtoupper($value)) !== null) {
                throw new InvalidArgumentException(
                    'A sort direction stands where a column is named, got "' . $value
                    . '". Write the direction as the value under the column it applies to,'
                    . ' or the whole term as an Expression.',
                );
            }

            // An Expression already says how it sorts, so no direction is
            // appended to it -- the same rule orderByRaw() follows.
            $list[] = $value instanceof self ? new Order($value, null) : new Order($value);
        }

        return $list;
    }

    /**
     * Reindex values as a list and reject anything PDO cannot bind.
     *
     * The element type is checked here rather than left to PDO so that the
     * failure names the offending value at the call site, instead of surfacing
     * as a bind error once the expression reaches a statement.
     *
     * @param  array<int|string, mixed> $values Values to bind, in placeholder order
     * @param  string                   $label  Noun for the message, naming what the caller passed
     * @return list<scalar|null>        Values as a list
     * @throws InvalidArgumentException When a value is neither scalar nor null
     */
    private static function toBindings(array $values, string $label): array
    {
        $bindings = [];

        foreach (array_values($values) as $index => $value) {
            if ($value !== null && !\is_scalar($value)) {
                throw new InvalidArgumentException(
                    $label . ' must be scalar or null, got ' . get_debug_type($value) . ' at index ' . $index . '.',
                );
            }

            $bindings[] = $value;
        }

        return $bindings;
    }

    /**
     * Build a comma separated list of positional placeholders.
     *
     * @param  int    $count Number of placeholders, always at least one
     * @return string Placeholders joined with ', '
     */
    private static function placeholders(int $count): string
    {
        return implode(', ', array_fill(0, $count, '?'));
    }
}
