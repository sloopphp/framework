<?php

declare(strict_types=1);

namespace Sloop\Database\Query;

use BcMath\Number;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use SensitiveParameter;
use Sloop\Database\CastMode;
use Sloop\Database\Connection;
use Sloop\Database\ConnectionRoute;
use Sloop\Database\Exception\DatabaseConfigException;
use Sloop\Database\Exception\DatabaseConnectionException;
use Sloop\Database\Exception\DatabaseException;
use Sloop\Database\Paginator;
use Sloop\Database\Result;
use UnexpectedValueException;

/**
 * A SELECT statement being built.
 *
 * Obtained from Connection::select() to read through one connection, or from
 * ConnectionManager::select() to read through a pool's read route; either way
 * what is handed over is a route and the grammar that writes the SQL. The
 * columns are named when the builder is made, and everything after that is
 * added by chaining.
 *
 * ```php
 * $rows = $connection->select('id', 'name')
 *     ->from('users')
 *     ->where('status', 'active')
 *     ->orderBy('created_at', 'DESC')
 *     ->limit(50)
 *     ->execute();
 * ```
 */
final class Select extends BuilderWhere
{
    /**
     * Name the combined rows are read under when a shortcut reads them from outside.
     *
     * @var string
     */
    private const string UNION_ALIAS = 'sloop_union';

    /**
     * Name a grouped statement's rows are read under when a shortcut folds them.
     *
     * @var string
     */
    private const string GROUPS_ALIAS = 'sloop_groups';

    /**
     * Name count() reads its tally under when it adds one beside the rows.
     *
     * The tally is written after every column of the statement, and of two
     * columns under one name a row keeps the rightmost, so a column of the
     * caller's that goes by the same name does not take its place.
     *
     * @var string
     */
    private const string COUNT_ALIAS = 'sloop_count';

    /**
     * Name under which value() and pluck() read their column beside a select list they keep.
     *
     * Written after every column of the statement, for the reason COUNT_ALIAS
     * gives. A plain column added under a name the select list already gives
     * leaves a sort by that name ambiguous on both servers, so when one does,
     * nameBesideSelectList() picks a free name instead.
     *
     * @var string
     */
    private const string VALUE_ALIAS = 'sloop_value';

    /**
     * Name under which pluck() reads its key column beside a select list it keeps.
     *
     * Written after every column of the statement, and renamed when the select
     * list gives the name already, as VALUE_ALIAS is.
     *
     * @var string
     */
    private const string KEY_ALIAS = 'sloop_key';

    /**
     * Name under which an aggregate is read beside a select list it keeps.
     *
     * Written after every column of the statement, for the reason COUNT_ALIAS
     * gives.
     *
     * @var string
     */
    private const string AGGREGATE_ALIAS = 'sloop_aggregate';

    /**
     * Columns to select; empty selects every column.
     *
     * A column paired with a name to return it under arrives here as the one
     * value that pairing makes, so what the Grammar reads is the same shape
     * whether the caller named the column or not.
     *
     * Keyed rather than a list because PHP hands a variadic whatever keys the
     * call produced. SelectSpec discards them when the statement is compiled,
     * so they never reach the SQL.
     *
     * @var array<array-key, string|Expression|SelectedColumn|WindowExpression|FunctionCall>
     */
    private array $columns;

    /**
     * What to read from, or null until from() names it.
     *
     * @var TableSource|null
     */
    private ?TableSource $from = null;

    /**
     * Terms of the GROUP BY clause, in the order they were added.
     *
     * @var list<string|Expression>
     */
    private array $groupings = [];

    /**
     * Parts of the HAVING clause, in the order they were added.
     *
     * @var list<WherePart>
     */
    private array $having = [];

    /**
     * Groups opened by havingOpen() and not yet closed.
     *
     * @var int
     */
    private int $openHavingGroups = 0;

    /**
     * Depth of HAVING groups below which the code running now may not close.
     *
     * No HAVING method hands this builder to a callback, but where() and
     * when() do, and what they hand over is this same builder with every
     * HAVING method on it. Without a floor a callback could close a group the
     * chain that called it had opened, and the conditions that chain writes
     * afterwards would land inside the parentheses the callback opened — with
     * the count of parentheses still balanced, so nothing downstream reports
     * it. What changes is not only where the brackets sit but what the clause
     * means: `(a OR b) AND c` written that way reaches the server as
     * `a OR (b AND c)`, which holds for a different set of groups.
     *
     * @var int
     */
    private int $havingFloor = 0;

    /**
     * Whether a callback returned with a HAVING group of its own still open.
     *
     * Remembered rather than raised where it happens, for the reason
     * BuilderWhere gives about the WHERE clause: the failure the callback was
     * already carrying would be replaced by this one.
     *
     * @var bool
     */
    private bool $havingLeftOpenInCallback = false;

    /**
     * How to hold the rows read, or null to hold nothing.
     *
     * @var RowLock|null
     */
    private ?RowLock $lock = null;

    /**
     * Milliseconds this statement may run for, or null to leave it to the session.
     *
     * @var int|null
     */
    private ?int $timeoutMs = null;

    /**
     * Preset converting the values this statement reads, or null to use the connection's.
     *
     * @var CastMode|null
     */
    private ?CastMode $castMode = null;

    /**
     * Statements named by the WITH clause, in the order they were given.
     *
     * The builder each one names is kept beside the value object, the way the
     * combined statements are kept: a SubQuery holds it out of reach, and it
     * has to be read again where the SQL is written, because a clause given to
     * it after it was named would otherwise be written inside this one.
     *
     * @var list<array{table: CommonTableExpression, query: Select}>
     */
    private array $commonTables = [];

    /**
     * Statements whose rows are added to this one's, in the order they were given.
     *
     * @var list<array{query: Select, all: bool}>
     */
    private array $unions = [];

    /**
     * Sort terms written inside this statement's own parentheses once others are added.
     *
     * What orderBy() collected before the first union() call moves here, and
     * what it collects afterwards sorts the combined rows.
     *
     * @var list<Order>
     */
    private array $ownOrders = [];

    /**
     * Row limit written inside this statement's own parentheses, or null for none.
     *
     * @var int|null
     */
    private ?int $ownLimit = null;

    /**
     * Rows skipped inside this statement's own parentheses, or null for none.
     *
     * @var int|null
     */
    private ?int $ownOffset = null;

    /**
     * Start a SELECT over the given columns.
     *
     * A column may be given as a pair of what to select and the name to return
     * it under, written `[$column, $name]`. What stands in the first place may
     * be a column name, an expression, a statement returning one value, a
     * window call, or a function call standing as an aggregate.
     *
     * A window call and an aggregate are checked against the grammar here
     * rather than once the statement is compiled, so a function this grammar
     * does not write says so at the line that named it.
     *
     * @internal Called by Connection and ConnectionManager, which start statements.
     *
     * @param  ConnectionRoute                                                               $route      Route asked for a connection when the statement runs
     * @param  Grammar                                                                       $grammar    Grammar that turns the collected parts into SQL
     * @param  string|Expression|WindowExpression|FunctionCall|array<int|string, mixed>|self ...$columns Columns to select, each on its own or paired with a name; none selects every column
     * @throws InvalidArgumentException                                                      When a statement is given without a name, a pair is not two elements or is not a list, its name is not a string or not a single name, what it selects cannot be selected, or the grammar writes no such window function or aggregate
     */
    public function __construct(
        ConnectionRoute $route,
        Grammar $grammar,
        string|Expression|WindowExpression|FunctionCall|array|self ...$columns,
    ) {
        parent::__construct($route, $grammar);

        $this->columns = array_map(self::toColumn(...), $columns);

        foreach ($this->columns as $column) {
            $selected = $column instanceof SelectedColumn ? $column->source : $column;

            if ($selected instanceof WindowExpression) {
                $grammar->windowFunction($selected->function);
            }

            if ($selected instanceof FunctionCall) {
                $grammar->aggregateFunction($selected->function);
            }
        }
    }

    /**
     * Read one argument of the select list, turning a pair into the column it names.
     *
     * A statement is only selectable as part of a pair. Both servers accept one
     * without a name, but then the column comes back keyed by the text of the
     * whole statement, so what the caller reads the rows by would change with
     * every edit to it.
     *
     * @param  string|Expression|WindowExpression|FunctionCall|array<int|string, mixed>|self $column What to select, on its own or paired with the name to return it under
     * @return string|Expression|SelectedColumn|WindowExpression|FunctionCall                The column, or the pair as one value
     * @throws InvalidArgumentException                                                      When a statement is given without a name, a pair is not two elements or is not a list, its name is not a string or not a single name, or what it selects cannot be selected
     */
    private static function toColumn(
        string|Expression|WindowExpression|FunctionCall|array|self $column,
    ): string|Expression|SelectedColumn|WindowExpression|FunctionCall {
        if ($column instanceof self) {
            throw new InvalidArgumentException(
                'A statement in the select list needs a name, because the server would return it under its own text;'
                . ' write it as [$statement, $name].',
            );
        }

        if (!\is_array($column)) {
            return $column;
        }

        if (\count($column) !== 2) {
            throw new InvalidArgumentException(
                'A named column is written as [$column, $name], so it has exactly two elements, got '
                . \count($column) . '.',
            );
        }

        if (array_keys($column) !== [0, 1]) {
            throw new InvalidArgumentException(
                'A named column is written as [$column, $name], so the column comes first and neither is keyed, got '
                . implode(', ', array_keys($column)) . ' as keys.',
            );
        }

        [$source, $alias] = $column;

        if (!\is_string($alias)) {
            throw new InvalidArgumentException(
                'The name a column is returned under must be a string, got ' . get_debug_type($alias) . '.',
            );
        }

        if (
            !\is_string($source)
            && !$source instanceof Expression
            && !$source instanceof WindowExpression
            && !$source instanceof FunctionCall
            && !$source instanceof self
        ) {
            throw new InvalidArgumentException(
                'A named column selects a column name, an Expression, a window call, an aggregate, or a statement, got '
                . get_debug_type($source) . '.',
            );
        }

        return new SelectedColumn($source instanceof self ? new SubQuery($source) : $source, $alias);
    }

    /**
     * Name what to read from: a table, or a statement standing in for one.
     *
     * A statement read as a table needs an alias, because its rows have no
     * name of their own and both servers refuse it without one. A table name
     * may take an alias as well, and then that is the name qualified columns
     * are written against.
     *
     * An alias carries the table prefix the way a table name does, so a column
     * written as `sub.id` reaches the same name the FROM clause introduced.
     *
     * The statement is read when this one is compiled, so a condition added to
     * it after it was handed over is part of what runs.
     *
     * @param  string|Select            $table Table name, optionally schema qualified, or a statement standing in for a table
     * @param  string|null              $alias Name to refer to the rows by, or null to refer to them by the table name
     * @return static                   This builder
     * @throws InvalidArgumentException When a statement is given without an alias, or an alias is not a single name
     */
    public function from(string|Select $table, ?string $alias = null): static
    {
        $this->from = new TableSource(
            $table instanceof self ? new SubQuery($table) : $table,
            $alias,
        );

        return $this;
    }

    /**
     * Add a column written as SQL to the select list.
     *
     * What is given goes into the statement as written, as with whereRaw();
     * values belong in the bindings.
     *
     * @param  string                   $sql      SQL of the column, with `?` where its values go
     * @param  array<int|string, mixed> $bindings Values for the placeholders, in order
     * @return static                   This builder
     * @throws InvalidArgumentException When the bindings are not a list
     */
    public function selectRaw(string $sql, array $bindings = []): static
    {
        $this->columns[] = Expression::of($sql, $bindings);

        return $this;
    }

    /**
     * Join a table, keeping only the rows that the ON clause pairs.
     *
     * The join becomes the one that on() and the methods beside it add
     * conditions to, until the next join() starts another. A join carries at
     * least one condition: one without any pairs every row with every other,
     * so the statement is refused when it is compiled rather than run.
     *
     * An alias names the joined rows the way from() names the table read from,
     * and carries the table prefix the same way, so a column written as `a.id`
     * reaches the name the join introduced. Every table in a statement goes by
     * a name of its own, so a table joined twice needs an alias on one of them.
     * The overlaps both servers are certain to refuse are refused when the
     * statement is compiled; Builder::requireJoinNamesDistinct() lists them.
     *
     * @param  string                   $table Table to join, optionally schema qualified
     * @param  string|null              $alias Name to refer to the joined rows by, or null to refer to them by the table name
     * @return static                   This builder
     * @throws LogicException           When the join before this one left a group of ON conditions open
     * @throws InvalidArgumentException When the alias is not a single name
     */
    public function join(string $table, ?string $alias = null): static
    {
        return $this->addJoin(JoinType::Inner, $table, $alias);
    }

    /**
     * Join a table, keeping every row read so far whether it pairs or not.
     *
     * Columns of the joined table read back as null for a row that found no
     * match.
     *
     * @param  string                   $table Table to join, optionally schema qualified
     * @param  string|null              $alias Name to refer to the joined rows by, or null to refer to them by the table name
     * @return static                   This builder
     * @throws LogicException           When the join before this one left a group of ON conditions open
     * @throws InvalidArgumentException When the alias is not a single name
     */
    public function leftJoin(string $table, ?string $alias = null): static
    {
        return $this->addJoin(JoinType::Left, $table, $alias);
    }

    /**
     * Join a table, keeping every row of it whether it pairs or not.
     *
     * @param  string                   $table Table to join, optionally schema qualified
     * @param  string|null              $alias Name to refer to the joined rows by, or null to refer to them by the table name
     * @return static                   This builder
     * @throws LogicException           When the join before this one left a group of ON conditions open
     * @throws InvalidArgumentException When the alias is not a single name
     */
    public function rightJoin(string $table, ?string $alias = null): static
    {
        return $this->addJoin(JoinType::Right, $table, $alias);
    }

    /**
     * Pair rows on a comparison between two columns.
     *
     * Called with two arguments the second one is the column to compare
     * against and the comparison is `=`; called with three the second one is
     * the operator.
     *
     * Both sides name columns: an ON clause pairs rows by comparing what they
     * hold, so a string here is read as an identifier and never as a value. A
     * comparison against a value belongs in where(), which keeps it out of the
     * pairing; where the value has to take part in the pairing itself — the
     * usual reason being a left join that would otherwise lose its unmatched
     * rows — write it as an Expression carrying its own binding, as in
     * `Expression::of('?', [$status])`.
     *
     * @param  string|Expression        $column    Column on the left, or an expression standing in for one
     * @param  string|Expression        $operator  Operator when a column follows, otherwise the column to compare against
     * @param  string|Expression|null   $reference Column on the right, when an operator was given
     * @return static                   This builder
     * @throws LogicException           When no join has been started
     * @throws InvalidArgumentException When the operator is not a supported comparison, or reads a keyword rather than a column
     */
    public function on(
        string|Expression $column,
        string|Expression $operator,
        string|Expression|null $reference = null,
    ): static {
        return $this->addOn(Conjunction::And, $column, $operator, $reference, \func_num_args());
    }

    /**
     * Pair rows on a comparison, joined to the one before it with AND.
     *
     * Same as on(); spelled out for a chain that reads better with the
     * conjunction named at every step.
     *
     * @param  string|Expression        $column    Column on the left, or an expression standing in for one
     * @param  string|Expression        $operator  Operator when a column follows, otherwise the column to compare against
     * @param  string|Expression|null   $reference Column on the right, when an operator was given
     * @return static                   This builder
     * @throws LogicException           When no join has been started
     * @throws InvalidArgumentException When the operator is not a supported comparison, or reads a keyword rather than a column
     */
    public function andOn(
        string|Expression $column,
        string|Expression $operator,
        string|Expression|null $reference = null,
    ): static {
        return $this->addOn(Conjunction::And, $column, $operator, $reference, \func_num_args());
    }

    /**
     * Pair rows on a comparison, joined to the one before it with OR.
     *
     * MySQL binds AND tighter than OR, so a comparison added after this one
     * joins to it rather than to the clause as a whole. Where the alternative
     * has to stay one whatever follows, open a group with orOnOpen().
     *
     * @param  string|Expression        $column    Column on the left, or an expression standing in for one
     * @param  string|Expression        $operator  Operator when a column follows, otherwise the column to compare against
     * @param  string|Expression|null   $reference Column on the right, when an operator was given
     * @return static                   This builder
     * @throws LogicException           When no join has been started
     * @throws InvalidArgumentException When the operator is not a supported comparison, or reads a keyword rather than a column
     */
    public function orOn(
        string|Expression $column,
        string|Expression $operator,
        string|Expression|null $reference = null,
    ): static {
        return $this->addOn(Conjunction::Or, $column, $operator, $reference, \func_num_args());
    }

    /**
     * Open a group of ON conditions, joined to what precedes it with AND.
     *
     * Everything added until the matching onClose() goes inside the
     * parentheses. The group belongs to the join being written now: the next
     * join() refuses to start while one is open.
     *
     * @return static         This builder
     * @throws LogicException When no join has been started
     */
    public function onOpen(): static
    {
        return $this->openOnGroup(Conjunction::And);
    }

    /**
     * Open a group of ON conditions, joined to what precedes it with AND.
     *
     * Same as onOpen(); spelled out for a chain that names the conjunction at
     * every step.
     *
     * @return static         This builder
     * @throws LogicException When no join has been started
     */
    public function andOnOpen(): static
    {
        return $this->openOnGroup(Conjunction::And);
    }

    /**
     * Open a group of ON conditions, joined to what precedes it with OR.
     *
     * @return static         This builder
     * @throws LogicException When no join has been started
     */
    public function orOnOpen(): static
    {
        return $this->openOnGroup(Conjunction::Or);
    }

    /**
     * Close the group of ON conditions opened last.
     *
     * @return static         This builder
     * @throws LogicException When no group is open
     */
    public function onClose(): static
    {
        return $this->closeOnGroup();
    }

    /**
     * Close the group of ON conditions opened last.
     *
     * @return static         This builder
     * @throws LogicException When no group is open
     */
    public function andOnClose(): static
    {
        return $this->closeOnGroup();
    }

    /**
     * Close the group of ON conditions opened last.
     *
     * The conjunction of a group is decided where it opens, so this reads the
     * same as onClose() and exists to end a chain that opened with orOnOpen()
     * in the matching spelling.
     *
     * @return static         This builder
     * @throws LogicException When no group is open
     */
    public function orOnClose(): static
    {
        return $this->closeOnGroup();
    }

    /**
     * Sort by a column, by an expression producing the sort key, or by a window call.
     *
     * A window call is taken here and not by UPDATE or DELETE, which keep the
     * narrower type they inherit: both servers refuse one in the ORDER BY of
     * either statement (MySQL 3593, MariaDB 4015).
     *
     * A window call is checked against the grammar here rather than once the
     * statement is compiled, so a function this grammar does not write says so
     * at the line that named it.
     *
     * @param  string|Expression|WindowExpression $column    Column to sort by, an expression producing the sort key, or a window call
     * @param  string                             $direction Sort direction as the SQL keyword, in any case; not to be given with an Expression
     * @return static                             This builder
     * @throws InvalidArgumentException           When the direction is neither ASC nor DESC, when one is given for an Expression, or when the grammar writes no such window function
     */
    public function orderBy(string|Expression|WindowExpression $column, string $direction = 'ASC'): static
    {
        if (!$column instanceof WindowExpression) {
            // Forwarded with the same number of arguments, since the parent
            // refuses a direction given alongside an Expression by counting them.
            return \func_num_args() > 1 ? parent::orderBy($column, $direction) : parent::orderBy($column);
        }

        $this->grammar->windowFunction($column->function);
        $this->orders[] = new Order($column, Direction::fromKeyword($direction));

        return $this;
    }

    /**
     * Fold the matching rows into one row per distinct set of these terms.
     *
     * The terms are added to whatever earlier calls collected, so grouping by
     * two columns can be written as one call or as two. Calling this with
     * nothing adds nothing, which lets a set of terms built up at runtime be
     * handed over without the caller checking whether anything ended up in it.
     *
     * A term may be an Expression where the grouping is over something the
     * grammar has no words for, such as `Expression::of('YEAR(created_at)')`.
     *
     * No sort direction is taken. MySQL 8.0 removed `GROUP BY x DESC` and
     * answers a statement carrying it with a syntax error while MariaDB still
     * takes it, so a builder offering the direction would compile on one server
     * and not on the other. Sort the groups with orderBy().
     *
     * @param  string|Expression ...$columns Columns to group by, or expressions standing in for them
     * @return static            This builder
     */
    public function groupBy(string|Expression ...$columns): static
    {
        foreach ($columns as $column) {
            $this->groupings[] = $column;
        }

        return $this;
    }

    /**
     * Narrow the groups down to those the comparison holds for.
     *
     * Called with two arguments the second one is the value and the comparison
     * is `=`; called with three the second one is the operator.
     *
     * Where a WHERE clause picks the rows that go into the groups, this picks
     * the groups themselves, so the left-hand side is usually an aggregate
     * written as an Expression: `having(Expression::of('COUNT(*)'), '>', 5)`. A
     * plain string is read as a column, and the server takes only one it was
     * told to group by.
     *
     * Without a GROUP BY both servers accept the clause. Over an aggregate
     * select list the rows form a single group, so this can narrow an
     * aggregate taken over the whole table; over plain columns both servers
     * read it row by row.
     *
     * @param  string|Expression                                $column   Column or aggregate to compare
     * @param  string|int|float|bool|Expression|ColumnName|null $operator Operator when a value follows, otherwise the value itself
     * @param  string|int|float|bool|Expression|ColumnName|null $value    Value to compare against, when an operator was given
     * @return static                                           This builder
     * @throws InvalidArgumentException                         When a column stands alone, the operator is not a string or a supported comparison, or null stands where the operator cannot read it
     */
    public function having(
        string|Expression $column,
        string|int|float|bool|Expression|ColumnName|null $operator = null,
        string|int|float|bool|Expression|ColumnName|null $value = null,
    ): static {
        return $this->addHaving(Conjunction::And, $column, $operator, $value, \func_num_args());
    }

    /**
     * Narrow the groups on a comparison, joined to the one before it with AND.
     *
     * Same as having(); spelled out for a chain that reads better with the
     * conjunction named.
     *
     * @param  string|Expression                                $column   Column or aggregate to compare
     * @param  string|int|float|bool|Expression|ColumnName|null $operator Operator when a value follows, otherwise the value itself
     * @param  string|int|float|bool|Expression|ColumnName|null $value    Value to compare against, when an operator was given
     * @return static                                           This builder
     * @throws InvalidArgumentException                         When a column stands alone, the operator is not a string or a supported comparison, or null stands where the operator cannot read it
     */
    public function andHaving(
        string|Expression $column,
        string|int|float|bool|Expression|ColumnName|null $operator = null,
        string|int|float|bool|Expression|ColumnName|null $value = null,
    ): static {
        return $this->addHaving(Conjunction::And, $column, $operator, $value, \func_num_args());
    }

    /**
     * Narrow the groups on a comparison, joined to the one before it with OR.
     *
     * @param  string|Expression                                $column   Column or aggregate to compare
     * @param  string|int|float|bool|Expression|ColumnName|null $operator Operator when a value follows, otherwise the value itself
     * @param  string|int|float|bool|Expression|ColumnName|null $value    Value to compare against, when an operator was given
     * @return static                                           This builder
     * @throws InvalidArgumentException                         When a column stands alone, the operator is not a string or a supported comparison, or null stands where the operator cannot read it
     */
    public function orHaving(
        string|Expression $column,
        string|int|float|bool|Expression|ColumnName|null $operator = null,
        string|int|float|bool|Expression|ColumnName|null $value = null,
    ): static {
        return $this->addHaving(Conjunction::Or, $column, $operator, $value, \func_num_args());
    }

    /**
     * Narrow the groups on a condition written as SQL.
     *
     * What is given here goes into the statement as written, for the reason
     * whereRaw() gives. Values belong in the bindings.
     *
     * @param  string                   $sql      SQL of the condition, with `?` where its values go
     * @param  array<int|string, mixed> $bindings Values for the placeholders, in order
     * @return static                   This builder
     * @throws InvalidArgumentException When the bindings are not a list
     */
    public function havingRaw(string $sql, array $bindings = []): static
    {
        $this->having[] = new RawCondition(Expression::of($sql, $bindings), Conjunction::And);

        return $this;
    }

    /**
     * Narrow the groups on a condition written as SQL, joined with OR.
     *
     * @param  string                   $sql      SQL of the condition, with `?` where its values go
     * @param  array<int|string, mixed> $bindings Values for the placeholders, in order
     * @return static                   This builder
     * @throws InvalidArgumentException When the bindings are not a list
     */
    public function orHavingRaw(string $sql, array $bindings = []): static
    {
        $this->having[] = new RawCondition(Expression::of($sql, $bindings), Conjunction::Or);

        return $this;
    }

    /**
     * Open a group of HAVING conditions, joined to what precedes it with AND.
     *
     * Everything added until the matching havingClose() goes inside the
     * parentheses, as whereOpen() describes for the WHERE clause.
     *
     * @return static This builder
     */
    public function havingOpen(): static
    {
        return $this->openHavingGroup(Conjunction::And);
    }

    /**
     * Open a group of HAVING conditions, joined to what precedes it with AND.
     *
     * Same as havingOpen(); spelled out for a chain that reads better with the
     * conjunction named.
     *
     * @return static This builder
     */
    public function andHavingOpen(): static
    {
        return $this->openHavingGroup(Conjunction::And);
    }

    /**
     * Open a group of HAVING conditions, joined to what precedes it with OR.
     *
     * @return static This builder
     */
    public function orHavingOpen(): static
    {
        return $this->openHavingGroup(Conjunction::Or);
    }

    /**
     * Close the group of HAVING conditions opened last.
     *
     * @return static         This builder
     * @throws LogicException When no group is open
     */
    public function havingClose(): static
    {
        return $this->closeHavingGroup();
    }

    /**
     * Close the group of HAVING conditions opened last.
     *
     * Same as havingClose(). How the group joins to what precedes it was
     * settled when it was opened, so naming the conjunction here only reads
     * back what the chain already said.
     *
     * @return static         This builder
     * @throws LogicException When no group is open
     */
    public function andHavingClose(): static
    {
        return $this->closeHavingGroup();
    }

    /**
     * Close the group of HAVING conditions opened last.
     *
     * Same as havingClose(), for the reason andHavingClose() gives.
     *
     * @return static         This builder
     * @throws LogicException When no group is open
     */
    public function orHavingClose(): static
    {
        return $this->closeHavingGroup();
    }

    /**
     * Hold every row this statement reads against reading and writing by others.
     *
     * The lock lasts as long as the transaction that took it, so this only
     * holds anything when the statement runs inside one; outside a transaction
     * the statement commits as it finishes and the lock goes with it. What
     * counts is whether the server has a transaction open, which is not always
     * what Connection::inTransaction() reports — a connection configured with
     * PDO::ATTR_AUTOCOMMIT off is in one from the start — so this is left to
     * the caller rather than checked here.
     *
     * Where the statement runs is the route's answer, so a builder started from
     * ConnectionManager::select() can take its lock on a replica when no
     * transaction is open on the primary; execute() describes that routing.
     *
     * The two arguments say what to do about a row someone else already holds.
     * They are alternatives rather than a pair: MySQL and MariaDB both reject a
     * statement asking for both.
     *
     * NOWAIT reaches the caller as a different exception on each server, and on
     * MariaDB that difference changes control flow: it reports the failure with
     * the code it uses for an ordinary lock wait, so transaction() counts it as
     * retryable and runs the callback again. Asking not to wait and then being
     * retried is the opposite of the intent, so pair NOWAIT with maxAttempts 1.
     * count() refuses NOWAIT outright, for the reason given there. That refusal
     * covers the statement count() writes, not the server behaviour behind it:
     * a COUNT written by hand through selectRaw() can reach the same swallowed
     * abort with nothing in the way. Which select lists do so is a property of
     * the server rather than of this class, and count() writes only one of
     * them, so the refusal is no wider than count().
     *
     * @param  bool                     $skipLocked Leave out the rows already held instead of waiting
     * @param  bool                     $noWait     Fail instead of waiting when a row is already held
     * @return static                   This builder
     * @throws InvalidArgumentException When both alternatives are asked for
     */
    public function forUpdate(bool $skipLocked = false, bool $noWait = false): static
    {
        if ($skipLocked && $noWait) {
            throw new InvalidArgumentException(
                'SKIP LOCKED and NOWAIT each say what to do about a row that is already locked, '
                    . 'so a statement takes one or the other.',
            );
        }

        $this->lock = match (true) {
            $skipLocked => RowLock::UpdateSkipLocked,
            $noWait     => RowLock::UpdateNoWait,
            default     => RowLock::Update,
        };

        return $this;
    }

    /**
     * Hold every row this statement reads against writing by others.
     *
     * Others can still read the rows and take the same lock. As with
     * forUpdate(), the lock lasts as long as the transaction that took it, and
     * where it runs is the route's answer rather than where the builder was
     * made.
     *
     * Landing on a replica matters more here than it does for forUpdate(). A
     * server kept read only refuses FOR UPDATE outright, so a misrouted
     * exclusive lock says so; it accepts LOCK IN SHARE MODE, so a misrouted
     * shared lock is taken on the wrong server and nothing reports it. Start
     * from Connection::select() when the lock has to be held where the writes
     * go.
     *
     * @return static This builder
     */
    public function sharedLock(): static
    {
        $this->lock = RowLock::Shared;

        return $this;
    }

    /**
     * Give the server a limit on how long to spend running this statement.
     *
     * Where the pool is configured with a timeout of its own, the one given
     * here is what applies to this statement. The limit is on the server's
     * side of the call, so it is the server that gives up. Whether it also
     * reports having done so is not something to rely on: both flavors were
     * measured staying silent, and a statement that was cut short can come
     * back as though it had finished. The database guide has the
     * measurements, and what to do instead.
     *
     * The limit belongs to the builder rather than to one way of running it,
     * so the shortcuts carry it too: count() and first() are limited by a
     * timeout set before them just as execute() is.
     *
     * Nothing about it appears in toSql() or toRawSql(). The limit is written
     * in when the statement is handed to a connection, since only then is it
     * known which server it is going to, and the two write it differently.
     *
     * @param  int                      $ms Milliseconds the statement may run for
     * @return static                   This builder
     * @throws InvalidArgumentException When the count of milliseconds is not positive
     */
    public function timeout(int $ms): static
    {
        if ($ms < 1) {
            throw new InvalidArgumentException(
                'A timeout is a count of milliseconds to run for, so it starts at 1; got ' . $ms
                    . '. Both servers read a zero as no limit at all, which is what leaving it unset already says.',
            );
        }

        $this->timeoutMs = $ms;

        return $this;
    }

    /**
     * Convert the values this statement reads under the given preset.
     *
     * What a pool is configured with applies to every statement on it; this
     * changes one. Passing Off is how a statement opts out of a pool that
     * converts, which a walk by a converted column has to do.
     *
     * The preset belongs to the builder rather than to one way of running it,
     * so the shortcuts carry it too: first() and value() read under it just as
     * execute() does.
     *
     * Nothing about it appears in toSql() or toRawSql(). The values are
     * converted after the rows come back, so there is nothing to write in.
     *
     * @param  CastMode       $mode Preset to read this statement under
     * @return static         This builder
     * @throws LogicException When the preset is Full and the bcmath extension is not loaded
     */
    public function castMode(CastMode $mode): static
    {
        if ($mode === CastMode::Full && !class_exists(Number::class)) {
            throw new LogicException('CastMode::Full needs the bcmath extension.');
        }

        $this->castMode = $mode;

        return $this;
    }

    /**
     * Add the rows of another statement, dropping rows read twice.
     *
     * The sort and row window set before the first call stay with this
     * statement and are written inside its own parentheses; those set after it
     * sort and cut the combined rows. A sort inside the parentheses needs a
     * limit beside it, since both servers drop one standing alone, so the
     * statement is refused when compiled rather than run with the sort ignored.
     * The same holds for the statement given here.
     *
     * A column the combined rows are sorted by is named as the rows come back,
     * without a table in front, since they belong to no table; `users.id` is
     * refused when compiled. A window call cannot sort them either, as both
     * servers refuse one after the last parenthesis: select it in each
     * statement under a name with `[$call, $name]`, and sort by that name.
     *
     * The statement is read when this one is compiled, so a condition added to
     * it after it was handed over is part of what runs.
     *
     * The shortcuts that change what is read — count(), exists(), the
     * aggregates, value(), pluck() and chunkById() — work over the combined
     * rows rather than the first statement, so a count is of the rows the
     * union returns. Reading them from outside needs each column to have a
     * name of its own: both servers refuse a first statement returning two
     * columns under one name there, such as the `id` of two joined tables,
     * where running the union itself goes through. Name them apart with
     * `[$column, $name]`.
     *
     * The statement being added carries no WITH clause of its own. A name is
     * declared on the statement it is added to, where the clause leads the
     * whole combination and every statement in it can read the name.
     *
     * @param  Select                   $query Statement whose rows are added
     * @return static                   This builder
     * @throws InvalidArgumentException When the statement being added carries a WITH clause
     */
    public function union(Select $query): static
    {
        return $this->addUnion($query, false);
    }

    /**
     * Add the rows of another statement, keeping rows read twice.
     *
     * Otherwise the same as union().
     *
     * @param  Select                   $query Statement whose rows are added
     * @return static                   This builder
     * @throws InvalidArgumentException When the statement being added carries a WITH clause
     */
    public function unionAll(Select $query): static
    {
        return $this->addUnion($query, true);
    }

    /**
     * Name a statement for this one to read from, as a table would be read.
     *
     * The name stands where a table name does, so from() and join() reach the
     * rows through it. Naming a statement once and reading it in several places
     * is what separates this from a subquery written at each of them.
     *
     * The columns may be named here rather than left to the body. Doing so
     * gives the rows names the body does not have to repeat, which is what a
     * recursive statement needs: a term referring to the name being defined is
     * read before the body names anything itself.
     *
     * @param  string                   $name    Name to read the rows under; a single name, not qualified
     * @param  self                     $query   Statement whose rows the name stands for
     * @param  array<int|string, mixed> $columns Columns to read the rows under, in order; empty leaves the naming to the body
     * @return static                   This builder
     * @throws InvalidArgumentException When the name or a column is qualified or empty, the name is already taken, or the statement carries a WITH clause of its own
     */
    public function with(string $name, self $query, array $columns = []): static
    {
        return $this->addCommonTable($name, $query, $columns, recursive: false);
    }

    /**
     * Name a statement whose body reads the name being defined.
     *
     * The body is written as its first rows and a statement adding more from
     * what the name already holds, which is how a chain of rows is walked:
     * `$seed->unionAll($step)`, where the step reads the name.
     *
     * SQL writes RECURSIVE once for the whole clause, so naming one statement
     * this way says it of every name the clause introduces. Both servers accept
     * the keyword over a body that never refers to itself, which is why nothing
     * else has to be said about the others.
     *
     * @param  string                   $name    Name to read the rows under; a single name, not qualified
     * @param  self                     $query   Statement whose rows the name stands for, referring to the name in one of its terms
     * @param  array<int|string, mixed> $columns Columns to read the rows under, in order; empty leaves the naming to the body
     * @return static                   This builder
     * @throws InvalidArgumentException When the name or a column is qualified or empty, the name is already taken, or the statement carries a WITH clause of its own
     */
    public function withRecursive(string $name, self $query, array $columns = []): static
    {
        return $this->addCommonTable($name, $query, $columns, recursive: true);
    }

    /**
     * Record a statement the WITH clause names.
     *
     * @param  string                   $name      Name to read the rows under
     * @param  self                     $query     Statement whose rows the name stands for
     * @param  array<int|string, mixed> $columns   Columns to read the rows under
     * @param  bool                     $recursive Whether the body refers to the name being defined
     * @return static                   This builder
     * @throws InvalidArgumentException When the name or a column is malformed, the name is already taken, or the statement carries a WITH clause of its own
     */
    private function addCommonTable(string $name, self $query, array $columns, bool $recursive): static
    {
        if ($query->commonTables !== []) {
            throw new InvalidArgumentException(
                'A statement named in a WITH clause carries no WITH clause of its own, and the one named '
                . $name . ' does. Name what it declares in this clause instead, where the rest of the'
                . ' statement can read it too.',
            );
        }

        $table = new CommonTableExpression($name, new SubQuery($query), $columns, $recursive);

        // Checked here as well as where the clause is written, so that a name
        // already taken says so at the call that gave it rather than when the
        // statement is run.
        ClauseParts::toCommonTables([...array_column($this->commonTables, 'table'), $table]);

        $this->commonTables[] = ['table' => $table, 'query' => $query];

        return $this;
    }

    /**
     * Read the WITH clause as the value objects a Grammar reads.
     *
     * @return list<CommonTableExpression> Statements the clause names, in the order they were given
     * @throws LogicException              When a statement named here carries a WITH clause of its own
     */
    private function toCommonTables(): array
    {
        foreach ($this->commonTables as ['table' => $table, 'query' => $query]) {
            self::requireNamedStatementHasNoClause($table->name, $query);
        }

        return array_column($this->commonTables, 'table');
    }

    /**
     * Record a statement to add, moving the sort and row window aside on the first one.
     *
     * @param  Select                   $query Statement whose rows are added
     * @param  bool                     $all   Whether rows read twice are kept
     * @return static                   This builder
     * @throws InvalidArgumentException When the statement being added carries a WITH clause of its own
     */
    private function addUnion(Select $query, bool $all): static
    {
        if ($query->commonTables !== []) {
            // Each added statement is written inside parentheses, and MariaDB
            // refuses a WITH clause there. The clause of the statement being
            // added to leads the whole combination, so a name declared there is
            // in reach of every statement in it.
            throw new InvalidArgumentException(
                'A statement added to a union carries no WITH clause of its own.'
                . ' Name what it declares on the statement the union is added to.',
            );
        }

        if ($this->unions === []) {
            $this->ownOrders = $this->orders;
            $this->ownLimit  = $this->limit;
            $this->ownOffset = $this->offset;
            $this->orders    = [];
            $this->limit     = null;
            $this->offset    = null;
        }

        $this->unions[] = ['query' => $query, 'all' => $all];

        return $this;
    }

    /**
     * Write this statement as SQL together with the values its placeholders need.
     *
     * @return CompiledSql
     * @throws LogicException           When no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, or a statement nested in this one is refused for one of these
     * @throws InvalidArgumentException When an identifier is malformed, or an aggregate carries DISTINCT, a sort order or a separator it does not take
     */
    public function compile(): CompiledSql
    {
        return $this->compileReading(null, $this->limit, $this->offset);
    }

    /**
     * The SQL of this statement, with the placeholders left in place.
     *
     * @return string
     * @throws LogicException           When no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, or a statement nested in this one is refused for one of these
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
     * @throws LogicException           When no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, or a statement nested in this one is refused for one of these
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
     * @throws LogicException              When no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, or a statement nested in this one is refused for one of these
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
     * Write this statement as SQL, reading the given columns and row count.
     *
     * The shortcuts below each want a statement that differs from the one the
     * builder describes — fewer columns, one row instead of all of them, or a
     * condition and a sort of their own. They pass what they need here rather
     * than changing the builder, so calling a shortcut leaves the builder able
     * to run its own statement.
     *
     * An extra condition is joined to everything the builder collected as a
     * whole rather than appended to the end of it. Appending would put it
     * beside the last condition, and AND binds tighter than OR, so a WHERE the
     * caller wrote as `a OR b` would come back meaning `a OR (b AND extra)`.
     * The parentheses that avoid that are dropped again when the builder holds
     * no conditions, since an empty pair is not valid SQL.
     *
     * @param  array<array-key, string|Expression|SelectedColumn|WindowExpression|FunctionCall>|null $columns    Columns to read, or null for the ones the builder selects
     * @param  int|null                                                                              $limit      Most rows to read, or null for all of them
     * @param  int|null                                                                              $offset     Rows to skip first, or null to start at the top
     * @param  WherePart|null                                                                        $alsoWhere  Condition to require alongside the builder's own, or null for none
     * @param  Order|null                                                                            $thenBy     Sort term to add after the builder's own, or null for none
     * @param  bool                                                                                  $overGroups Whether a statement that groups its rows is read as a table of its own
     * @param  bool                                                                                  $overFolds  Whether a statement whose select list may fold its rows into one is read as a table of its own
     * @return CompiledSql
     * @throws LogicException                                                                        When no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, or a statement nested in this one is refused for one of these
     * @throws InvalidArgumentException                                                              When an identifier is malformed
     */
    private function compileReading(
        ?array $columns,
        ?int $limit,
        ?int $offset,
        ?WherePart $alsoWhere = null,
        ?Order $thenBy = null,
        bool $overGroups = false,
        bool $overFolds = false,
    ): CompiledSql {
        // Held rather than read again at the end: the guards below are methods,
        // and calling one declared on this class rather than inherited loses
        // what the check above established about the property.
        $from = $this->from
            ?? throw new LogicException('A SELECT reads from a table; call from() before compiling the statement.');

        $this->requireGroupsClosed();
        $this->requireMembershipSetsUnlimited();
        $this->requireJoinsUsable();
        $this->requireJoinNamesDistinct($from->source instanceof SubQuery ? null : $from->source, $from->alias, true);
        $this->requireHavingGroupsClosed();
        self::requireOffsetLimited($limit, $offset);

        if ($this->unions !== []) {
            $this->requireCombinedSortUnqualified();

            return $columns === null && $alsoWhere === null && $thenBy === null
                ? $this->compileUnion($from, $limit, $offset)
                : $this->compileOverUnion($columns, $limit, $offset, $alsoWhere, $thenBy);
        }

        if ($overGroups && $this->groupsRows()) {
            return $this->compileOverGroups($columns, $limit, $offset, $alsoWhere, $thenBy);
        }

        // The outer statement cuts at this limit, so cutting the inner one at
        // the same count leaves the answer as it is, and a lock written on the
        // inner one then stops where the shortcut's own limit stops it. That
        // holds because the only callers, count() and exists(), pass no offset,
        // extra condition or extra sort for the outer statement.
        if ($overFolds && $this->mayFoldRows()) {
            return $this->compileOverGroups($columns, $limit, $offset, $alsoWhere, $thenBy, $limit);
        }

        $conditions = $alsoWhere === null ? $this->conditions : [
            new GroupBoundary(GroupEdge::Open),
            ...$this->conditions,
            new GroupBoundary(GroupEdge::Close),
            $alsoWhere,
        ];

        return $this->grammar->compileSelect(new SelectSpec(
            from:       $from,
            columns:    $columns ?? $this->columns,
            joins:      $this->joins,
            conditions: $conditions,
            groupings:  $this->groupings,
            having:     $this->having,
            orders:       $thenBy === null ? $this->orders : [...$this->orders, $thenBy],
            limit:        $limit,
            offset:       $offset,
            lock:         $this->lock,
            commonTables: $this->toCommonTables(),
        ));
    }

    /**
     * Write this statement together with the ones added to it.
     *
     * @param  TableSource              $from   What this statement reads from
     * @param  int|null                 $limit  Most combined rows to read, or null for all of them
     * @param  int|null                 $offset Combined rows to skip first, or null to start at the top
     * @return CompiledSql
     * @throws LogicException           When the statement holds a lock, the combined rows are sorted by a window call, a statement sorts inside its parentheses without a limit, a statement carries a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, an offset has no limit, a window's RANGE frame has an offset without exactly one sort term, or a statement added or nested names no table, left a group of conditions, of ON conditions or of HAVING conditions open, joins a table with no ON condition or under a name both servers are certain to refuse, has an offset without a limit, holds an IN test whose set carries a limit, is combined by union() with a lock, a sort or a WITH clause it cannot carry, or names in its WITH clause a statement that carries one of its own
     * @throws InvalidArgumentException When an identifier is malformed
     */
    private function compileUnion(TableSource $from, ?int $limit, ?int $offset): CompiledSql
    {
        if ($this->lock !== null) {
            throw new LogicException(
                'A combined statement has no place for a lock that both servers read the same way:'
                    . ' written after the last parenthesis, MariaDB refuses it and MySQL takes it.'
                    . ' Drop the forUpdate()/sharedLock() call.',
            );
        }

        foreach ($this->orders as $order) {
            if ($order->column instanceof WindowExpression) {
                throw new LogicException(
                    'A window call cannot sort the combined rows: both servers refuse one after the last'
                        . ' parenthesis. Select it in each statement under a name with [$call, $name], and sort'
                        . ' by that name after union().',
                );
            }
        }

        self::requireSortBounded($this->ownOrders, $this->ownLimit);
        self::requireOffsetLimited($this->ownLimit, $this->ownOffset);

        $unions = [];

        foreach ($this->unions as ['query' => $query, 'all' => $all]) {
            self::requireSortBounded($query->orders, $query->limit);
            self::requireNoCommonTables($query);

            $unions[] = new Union(new SubQuery($query), $all);
        }

        return $this->grammar->compileUnion(new UnionSpec(
            first: new SelectSpec(
                from:       $from,
                columns:    $this->columns,
                joins:      $this->joins,
                conditions: $this->conditions,
                groupings:  $this->groupings,
                having:     $this->having,
                orders:     $this->ownOrders,
                limit:      $this->ownLimit,
                offset:     $this->ownOffset,
            ),
            unions:       $unions,
            orders:       $this->orders,
            limit:        $limit,
            offset:       $offset,
            commonTables: $this->toCommonTables(),
        ));
    }

    /**
     * Write a statement reading the combined rows as a table of its own.
     *
     * Changing the select list of the first statement would reach no other:
     * the servers would refuse the mismatched column counts, or a condition
     * added to the first statement alone would narrow only its rows. Reading
     * the combined rows from outside gives each shortcut the rows the union
     * returns. The sort is written on the outer statement, among the rows it
     * reads.
     *
     * The builder's own columns are read back as every column the combined
     * rows carry rather than written out again. Outside the parentheses they
     * go by the names the rows come back under, so a column the first
     * statement wrote as `users.id` or `UPPER(name) AS n` could not be named
     * there as it was written.
     *
     * @param  array<array-key, string|Expression|SelectedColumn|WindowExpression|FunctionCall>|null $columns   Columns to read from the combined rows, or null for every one of them
     * @param  int|null                                                                              $limit     Most rows to read, or null for all of them
     * @param  int|null                                                                              $offset    Rows to skip first, or null to start at the top
     * @param  WherePart|null                                                                        $alsoWhere Condition on the combined rows, or null for none
     * @param  Order|null                                                                            $thenBy    Sort term to add after the builder's own, or null for none
     * @return CompiledSql
     * @throws LogicException                                                                        When the statement holds a lock, a statement sorts inside its parentheses without a limit, a statement carries a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, an offset has no limit, a window's RANGE frame has an offset without exactly one sort term, or a statement added or nested names no table, left a group of conditions, of ON conditions or of HAVING conditions open, joins a table with no ON condition or under a name both servers are certain to refuse, has an offset without a limit, holds an IN test whose set carries a limit, is combined by union() with a lock, a sort or a WITH clause it cannot carry, or names in its WITH clause a statement that carries one of its own
     * @throws InvalidArgumentException                                                              When an identifier is malformed
     */
    private function compileOverUnion(
        ?array $columns,
        ?int $limit,
        ?int $offset,
        ?WherePart $alsoWhere,
        ?Order $thenBy,
    ): CompiledSql {
        // The WITH clause stays on the outer statement rather than going inside
        // the parentheses with the rest: a name it introduces is in reach of
        // the statements being combined either way, and MariaDB refuses the
        // clause written inside them.
        $combined               = clone $this;
        $combined->orders       = [];
        $combined->limit        = null;
        $combined->offset       = null;
        $combined->commonTables = [];

        return $this->grammar->compileSelect(new SelectSpec(
            from:         new TableSource(new SubQuery($combined), self::UNION_ALIAS),
            columns:      $columns ?? [],
            conditions:   $alsoWhere === null ? [] : [$alsoWhere],
            orders:       $thenBy === null ? $this->orders : [...$this->orders, $thenBy],
            limit:        $limit,
            offset:       $offset,
            commonTables: $this->toCommonTables(),
        ));
    }

    /**
     * Write a statement reading the rows of this one as a table of its own.
     *
     * Used for a grouped statement, and, by count() and exists() only, for one
     * whose select list may fold its rows into one; the name and the alias
     * come from the first of these. A call written beside a GROUP BY is taken
     * once per group, and a cursor written as a condition is read before the
     * rows are grouped, so neither can be put on a grouped statement itself. A
     * select list that folds the rows cannot be replaced either: the rows
     * would stop folding, and the shortcut would read one row per match where
     * execute() returns one. Reading the rows from outside gives each shortcut
     * the rows execute() returns. Because they are read as a table, the
     * statement has to return each column under a name of its own, or both
     * servers refuse it.
     *
     * The sort stays inside, so a sort the statement cannot carry fails the
     * shortcut the way it fails execute() instead of being read past. The row
     * window the builder holds is left out, as count() leaves it out of a
     * statement it counts directly; a limit for the inner statement is given
     * separately. The lock stays inside as well: both servers hold the rows the
     * inner statement reads, and neither holds anything for a lock written on
     * the outer one.
     *
     * @param  array<array-key, string|Expression|SelectedColumn|WindowExpression|FunctionCall>|null $columns     Columns to read from the rows the statement returns, or null for every one of them
     * @param  int|null                                                                              $limit       Most rows to read, or null for all of them
     * @param  int|null                                                                              $offset      Rows to skip first, or null to start at the top
     * @param  WherePart|null                                                                        $alsoWhere   Condition on the rows the statement returns, or null for none
     * @param  Order|null                                                                            $thenBy      Sort term for the rows the statement returns, or null for none
     * @param  int|null                                                                              $limitInside Most rows the inner statement returns, or null for all of them
     * @return CompiledSql
     * @throws LogicException                                                                        When a statement named in a WITH clause carries one of its own, an offset has no limit, a window's RANGE frame has an offset without exactly one sort term, or a nested statement names no table, left a group of conditions, of ON conditions or of HAVING conditions open, joins a table with no ON condition or under a name both servers are certain to refuse, has an offset without a limit, holds an IN test whose set carries a limit, is combined by union() with a lock, a sort or a WITH clause it cannot carry, or names in its WITH clause a statement that carries one of its own
     * @throws InvalidArgumentException                                                              When an identifier is malformed
     */
    private function compileOverGroups(
        ?array $columns,
        ?int $limit,
        ?int $offset,
        ?WherePart $alsoWhere,
        ?Order $thenBy,
        ?int $limitInside = null,
    ): CompiledSql {
        // The WITH clause is written once, on the outer statement. A name it
        // introduces is in reach of the grouped statement from there, and left
        // on the inner one as well the clause and its values would be written
        // twice.
        $grouped               = clone $this;
        $grouped->limit        = $limitInside;
        $grouped->offset       = null;
        $grouped->commonTables = [];

        return $this->grammar->compileSelect(new SelectSpec(
            from:         new TableSource(new SubQuery($grouped), self::GROUPS_ALIAS),
            columns:      $columns ?? [],
            conditions:   $alsoWhere === null ? [] : [$alsoWhere],
            orders:       $thenBy === null ? [] : [$thenBy],
            limit:        $limit,
            offset:       $offset,
            commonTables: $this->toCommonTables(),
        ));
    }

    /**
     * Refuse a column named by its table where a shortcut reads the rows from outside.
     *
     * Combined rows, and grouped rows a shortcut folds or walks, are read as a
     * table of their own. They belong to no table there, so a column is found
     * among them only by the name it comes back under. Both servers refuse the
     * table in front with 1054.
     *
     * @param  string         $method     Name of the method being asked for
     * @param  string         $column     Column the shortcut reads
     * @param  bool           $overGroups Whether the shortcut reads a grouped statement as a table of its own
     * @return void
     * @throws LogicException When the rows are read from outside and the column has a table in front
     */
    private function requireReadableFromOutside(string $method, string $column, bool $overGroups): void
    {
        if (!str_contains($column, '.')) {
            return;
        }

        if ($this->unions !== []) {
            throw new LogicException(
                $method . '() reads the combined rows as a table of their own, whose rows belong to no table, so "'
                    . $column . '" cannot be found there. Name the column alone, or by the name given with'
                    . ' [$column, $name].',
            );
        }

        if (!$overGroups || !$this->groupsRows()) {
            return;
        }

        throw new LogicException(
            $method . '() reads a grouped statement as a table of its own, whose rows belong to no table, so "'
                . $column . '" cannot be found there. Name the column alone, or by the name given with'
                . ' [$column, $name].',
        );
    }

    /**
     * Refuse a sort of the combined rows that names a column by its table.
     *
     * The combined rows belong to no table, so a column is found among them
     * only by the name it comes back under. Both servers refuse the table in
     * front: with 1250 when the sort follows the last parenthesis, and with
     * 1054 when a shortcut writes it on the statement reading the combined
     * rows.
     *
     * @return void
     * @throws LogicException When a sort term is a column name with a table in front
     */
    private function requireCombinedSortUnqualified(): void
    {
        foreach ($this->orders as $order) {
            if (\is_string($order->column) && str_contains($order->column, '.')) {
                throw new LogicException(
                    'The combined rows belong to no table, so they are sorted by the name a column comes back'
                        . ' under; both servers refuse "' . $order->column . '" there. Sort by the column name'
                        . ' alone, or by the name given with [$column, $name].',
                );
            }
        }
    }

    /**
     * Whether this statement, or any statement combined with it, carries a row limit.
     *
     * Once union() is called the limit written before it belongs to the first
     * statement and a limit written after it to the combined rows; a statement
     * added may carry one of its own, and may itself be a union.
     *
     * @return bool True when any of those carries a limit
     */
    #[\Override]
    protected function carriesRowLimit(): bool
    {
        if (parent::carriesRowLimit() || $this->ownLimit !== null) {
            return true;
        }

        foreach ($this->unions as ['query' => $query]) {
            if ($query->carriesRowLimit()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Refuse an offset that has no limit to go with it.
     *
     * MySQL writes OFFSET only after a LIMIT. Neither value is wrong on its
     * own, and limit() may still be called after offset(), so the statement is
     * refused when it is compiled, as one missing a call rather than one given
     * a bad argument.
     *
     * @param  int|null       $limit  Row limit, or null for none
     * @param  int|null       $offset Rows to skip, or null for none
     * @return void
     * @throws LogicException When there is an offset and no limit
     */
    private static function requireOffsetLimited(?int $limit, ?int $offset): void
    {
        if ($offset === null || $limit !== null) {
            return;
        }

        throw new LogicException(
            'An offset needs a limit, because MySQL has no OFFSET without LIMIT. Call limit() as well as offset().',
        );
    }

    /**
     * Refuse a sort written inside a statement's parentheses without a limit beside it.
     *
     * Both servers drop such a sort without saying so, since the order rows take
     * inside one statement says nothing about their order once combined.
     *
     * @param  list<Order>    $orders Sort terms inside the parentheses
     * @param  int|null       $limit  Row limit inside the parentheses, or null for none
     * @return void
     * @throws LogicException When there is a sort and no limit
     */
    private static function requireSortBounded(array $orders, ?int $limit): void
    {
        if ($orders === [] || $limit !== null) {
            return;
        }

        throw new LogicException(
            'A statement combined with others sorts its own rows only to choose which of them a limit keeps;'
                . ' without one, both servers drop the sort. Add a limit() before union(), or sort the'
                . ' combined rows by calling orderBy() after it.',
        );
    }

    /**
     * Refuse a statement that carries a WITH clause into another's parentheses.
     *
     * Checked again here rather than only where the statement was added,
     * because the two are the same object: a clause given to it afterwards
     * would otherwise reach the SQL, and MariaDB refuses one inside the
     * parentheses of a combined statement.
     *
     * @param  self           $query Statement combined with this one
     * @return void
     * @throws LogicException When the statement carries a WITH clause
     */
    private static function requireNoCommonTables(self $query): void
    {
        if ($query->commonTables === []) {
            return;
        }

        throw new LogicException(
            'A statement added to a union carries no WITH clause of its own, and one was given to it'
                . ' after it was added. Name what it declares on the statement the union is added to.',
        );
    }

    /**
     * Refuse a statement named by this clause that carries a clause of its own.
     *
     * Checked again where the clause is written, for the same reason the union
     * path is: the statement is held rather than copied, so a clause given to
     * it after it was named would otherwise reach the SQL. Both servers read a
     * nested clause, so what this keeps is the one way of saying it that the
     * builder offers, rather than a difference between the servers.
     *
     * @param  string         $name  Name the statement was given, to say which one it is
     * @param  self           $query Statement the clause names
     * @return void
     * @throws LogicException When the statement carries a WITH clause
     */
    private static function requireNamedStatementHasNoClause(string $name, self $query): void
    {
        if ($query->commonTables === []) {
            return;
        }

        throw new LogicException(
            'A statement named in a WITH clause carries no WITH clause of its own, and one was given to '
                . $name . ' after it was named. Name what it declares in this clause instead, where the'
                . ' rest of the statement can read it too.',
        );
    }

    /**
     * Run a statement that reads the given columns and row count.
     *
     * @param  array<array-key, string|Expression|SelectedColumn|WindowExpression|FunctionCall>|null $columns    Columns to read, or null for the ones the builder selects
     * @param  int|null                                                                              $limit      Most rows to read, or null for all of them
     * @param  int|null                                                                              $offset     Rows to skip first, or null to start at the top
     * @param  WherePart|null                                                                        $alsoWhere  Condition to require alongside the builder's own, or null for none
     * @param  Order|null                                                                            $thenBy     Sort term to add after the builder's own, or null for none
     * @param  bool                                                                                  $overGroups Whether a statement that groups its rows is read as a table of its own
     * @param  bool                                                                                  $overFolds  Whether a statement whose select list may fold its rows into one is read as a table of its own
     * @return Result                                                                                Rows the statement read
     * @throws LogicException                                                                        When no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, or a statement nested in this one is refused for one of these
     * @throws InvalidArgumentException                                                              When an identifier is malformed
     * @throws DatabaseConfigException                                                               When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException                                                           When the connection cannot be obtained
     * @throws DatabaseException                                                                     When the statement fails, or a persistent connection carries a residual transaction that cannot be rolled back
     * @throws UnexpectedValueException                                                              When the driver returns a value outside the types it contracts to
     */
    private function runReading(
        #[SensitiveParameter]
        ?array $columns,
        ?int $limit,
        ?int $offset,
        #[SensitiveParameter]
        ?WherePart $alsoWhere = null,
        ?Order $thenBy = null,
        bool $overGroups = false,
        bool $overFolds = false,
    ): Result {
        $compiled = $this->compileReading($columns, $limit, $offset, $alsoWhere, $thenBy, $overGroups, $overFolds);

        return $this->route->runRead(
            fn (Connection $connection): Result => $connection->query($compiled->sql, $compiled->bindings, $this->timeoutMs, $this->castMode),
        );
    }

    /**
     * Run this statement and return the rows it read.
     *
     * The connection is asked for here rather than when the builder was made,
     * so where this runs is whatever the route answers now. A builder started
     * from a connection stays on it; one started from ConnectionManager::select()
     * can land on either route, which that method describes.
     *
     * @return Result                      Rows the statement read
     * @throws LogicException              When no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, or a statement nested in this one is refused for one of these
     * @throws InvalidArgumentException    When an identifier is malformed, or an aggregate carries DISTINCT, a sort order or a separator it does not take
     * @throws DatabaseConfigException     When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException When the connection cannot be obtained
     * @throws DatabaseException           When the statement fails, or a persistent connection carries a residual transaction that cannot be rolled back
     * @throws UnexpectedValueException    When the driver returns a value outside the types it contracts to
     */
    public function execute(): Result
    {
        return $this->runReading(null, $this->limit, $this->offset);
    }

    /**
     * Read the first row this statement matches.
     *
     * Asks the server for one row rather than reading every match and keeping
     * the first, so an unbounded statement stays cheap here. Any row window
     * already set is narrowed to that one row; the offset is kept, so
     * offset(1)->first() reads the second row.
     *
     * @return array<array-key, int|float|string|bool|DateTimeImmutable|Number|null>|null The row, or null when nothing matched
     * @throws LogicException                                                             When no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, or a statement nested in this one is refused for one of these
     * @throws InvalidArgumentException                                                   When an identifier is malformed, or an aggregate carries DISTINCT, a sort order or a separator it does not take
     * @throws DatabaseConfigException                                                    When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException                                                When the connection cannot be obtained
     * @throws DatabaseException                                                          When the statement fails
     * @throws UnexpectedValueException                                                   When the driver returns a value outside the types it contracts to
     */
    public function first(): ?array
    {
        return $this->runReading(null, 1, $this->offset)->first();
    }

    /**
     * Read one column of the first row this statement matches.
     *
     * The select list is replaced by the named column, so nothing else is sent
     * back over the wire. The row window is treated as first() treats it: the
     * limit is narrowed to one row and the offset is kept, so
     * offset(1)->value('name') reads the second row's name.
     *
     * A statement whose sort names a name its select list gives, or is an
     * Expression or a window call while the select list gives one, cannot
     * have its select list replaced alone, as count() describes. When every
     * name the sort names renames a plain column, no output name stands twice
     * and nothing selects every column, those names are replaced in the sort
     * by the columns they rename and the select list is replaced as above.
     * Otherwise the select list and the sort are kept and the column is read
     * as one more column after them, so the rest of the row is sent too, and
     * the server judges the sort as it judges it for execute(). A select list
     * holding an aggregate or an Expression is kept the same way whenever the
     * sort names one of its names or is an Expression or a window call, though
     * the column read beside an aggregate is no longer one execute() would read:
     * under ONLY_FULL_GROUP_BY the server refuses it, and otherwise it answers
     * with the column of one of the matched rows.
     *
     * @param  string                                              $column Column to read
     * @return int|float|string|bool|DateTimeImmutable|Number|null Its value, or null when nothing matched
     * @throws LogicException                                      When no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, a statement nested in this one is refused for one of these, or the statement is combined with others and a column is named with its table
     * @throws InvalidArgumentException                            When an identifier is malformed, or an aggregate carries DISTINCT, a sort order or a separator it does not take
     * @throws DatabaseConfigException                             When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException                         When the connection cannot be obtained
     * @throws DatabaseException                                   When the statement fails
     * @throws UnexpectedValueException                            When the driver returns a value outside the types it contracts to
     */
    public function value(string $column): int|float|string|bool|DateTimeImmutable|Number|null
    {
        $this->requireReadableFromOutside('value', $column, false);

        $replaceable = $this->replaceableBesideSort();

        if ($replaceable === null) {
            $alias = $this->nameBesideSelectList(self::VALUE_ALIAS);
            $kept  = $this->runReading([...$this->columns, new SelectedColumn($column, $alias)], 1, $this->offset)->first();

            return $kept === null ? null : ($kept[$alias] ?? null);
        }

        $row = $replaceable->runReading([$column], 1, $this->offset)->first();

        // The select list held one column, so the row holds one value. Reading
        // it by position rather than by name keeps this working for a column
        // written as `users`.`name`, which comes back keyed as name. A row that
        // was never read stands in as an empty one and falls through to null.
        return array_values($row ?? [])[0] ?? null;
    }

    /**
     * Read every row this statement matches, as an array.
     *
     * The same rows execute() would return, without going through Result.
     *
     * @return list<array<array-key, int|float|string|bool|DateTimeImmutable|Number|null>> Rows in the order they were read
     * @throws LogicException                                                              When no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, or a statement nested in this one is refused for one of these
     * @throws InvalidArgumentException                                                    When an identifier is malformed, or an aggregate carries DISTINCT, a sort order or a separator it does not take
     * @throws DatabaseConfigException                                                     When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException                                                 When the connection cannot be obtained
     * @throws DatabaseException                                                           When the statement fails
     * @throws UnexpectedValueException                                                    When the driver returns a value outside the types it contracts to
     */
    public function get(): array
    {
        return $this->execute()->asArray();
    }

    /**
     * Count the rows this statement matches.
     *
     * The select list is replaced by COUNT(*), so the server counts rather
     * than sending the rows back, and the row window is dropped. LIMIT and
     * OFFSET apply to the single row COUNT(*) produces rather than to the rows
     * counted, so they can only throw that row away: limit(10)->count() would
     * still report every match, while offset(1)->count() would read no row at
     * all. Counting what the conditions match is the only reading of count()
     * the window can serve.
     *
     * A statement that groups its rows is read as a table of its own, so what
     * comes back is the number of groups: the rows execute() would return,
     * with the row window dropped for the reason above. Written beside the
     * GROUP BY, COUNT(*) would be taken once per group, and the first of those
     * counts would be read as the whole.
     *
     * A statement whose select list may fold its rows into one is read the
     * same way, so a statement selecting only aggregates counts as the single
     * row it returns, even when nothing matches. Which statements those are is
     * told by mayFoldRows(). Read as a table, such a statement has to return
     * each column under a name of its own: two columns under one name are
     * refused by both servers here, though execute() returns them.
     *
     * A statement read neither way whose select list gives a name, and whose
     * sort names one of those names or is an Expression or a window call, as
     * sortsBySelectedName() tells, cannot have its select list replaced alone:
     * the sort would point at nothing. When every name the sort names renames
     * a plain column, no output name stands twice and nothing selects every
     * column, those names are replaced in the sort by the columns they rename
     * and COUNT(*) is read as above. Otherwise the select list and the sort
     * are kept, COUNT(*) OVER () is added as one more column, and one row is
     * read: the count is that column, or 0 when no row comes back. The server
     * then judges the sort as it judges it for execute(), so a sort it finds
     * ambiguous there is refused here too.
     *
     * A NOWAIT lock is refused rather than counted; requireCountableLock()
     * says why. The other locks are left alone: a plain FOR UPDATE waits and
     * then reports the wait, and SKIP LOCKED counts what it could take.
     *
     * @return int                         How many rows matched
     * @throws LogicException              When no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, a statement nested in this one is refused for one of these, or the lock is NOWAIT
     * @throws InvalidArgumentException    When an identifier is malformed, or an aggregate carries DISTINCT, a sort order or a separator it does not take
     * @throws DatabaseConfigException     When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException When the connection cannot be obtained
     * @throws DatabaseException           When the statement fails
     * @throws UnexpectedValueException    When the driver returns a value outside the types it contracts to, or a count that is not an integer
     */
    public function count(): int
    {
        $this->requireCountableLock('count');

        if (!$this->sortsBySelectedName()) {
            return self::readCount(
                $this->runReading([Expression::of('COUNT(*)')], null, null, overGroups: true, overFolds: true),
            );
        }

        $orders = $this->sortWithColumnsForAliases();

        if ($orders !== null) {
            $counted         = clone $this;
            $counted->orders = $orders;

            return self::readCount($counted->runReading([Expression::of('COUNT(*)')], null, null));
        }

        $tally = new SelectedColumn(Expression::count()->over(), self::COUNT_ALIAS);
        $row   = $this->runReading([...$this->columns, $tally], 1, null)->first();

        return $row === null ? 0 : self::requireCount($row[self::COUNT_ALIAS] ?? null);
    }

    /**
     * Read the count a statement selecting only COUNT(*) returned.
     *
     * @param  Result                   $result Rows of the statement, one row of one column
     * @return int                      The count
     * @throws UnexpectedValueException When the value read is not an integer
     */
    private static function readCount(Result $result): int
    {
        return self::requireCount(array_values($result->first() ?? [])[0] ?? null);
    }

    /**
     * Take a value read as a count, refusing one that is not an integer.
     *
     * @param  int|float|string|bool|DateTimeImmutable|Number|null $count Value the server returned
     * @return int                                                 The count
     * @throws UnexpectedValueException                            When the value is not an integer
     */
    private static function requireCount(int|float|string|bool|DateTimeImmutable|Number|null $count): int
    {
        if (!\is_int($count)) {
            throw new UnexpectedValueException(
                'COUNT(*) returned ' . get_debug_type($count) . ' where an integer was expected.',
            );
        }

        return $count;
    }

    /**
     * Tell whether this statement matches any row.
     *
     * Unless the statement groups its rows, as described below, asks for a
     * single constant row rather than the columns the builder names, so
     * neither the row contents nor the remaining matches are sent.
     * The row window is dropped for the same reason count() drops it: whether
     * the conditions match anything does not depend on which slice of the
     * matches would have been returned.
     *
     * Under SKIP LOCKED this answers whether a row is there for the taking
     * rather than whether one exists: a match another session holds is passed
     * over, so a row that is present reads as absent while it is held.
     *
     * A statement whose select list may fold its rows into one, as
     * mayFoldRows() tells, is asked whether it returns a row rather than
     * whether a row matches, by reading it as a table of its own: one
     * selecting only aggregates returns its single row even when nothing
     * matches, so this answers true for it. As with count(), such a statement
     * returning two columns under one name is refused by both servers.
     *
     * A statement combined with no other that groups its rows, as
     * groupsRows() tells, keeps its own select list and is read for its first
     * row: HAVING and the sort may name
     * what it selects, so replacing the list would leave them pointing at
     * nothing. Its first row is sent and converted as get() converts it, and
     * a select list the server refuses for get(), such as a column outside
     * the GROUP BY under ONLY_FULL_GROUP_BY, is refused here as well.
     *
     * A statement read neither way whose sort names a name its select list
     * gives, or is an Expression or a window call while the select list gives
     * one, as sortsBySelectedName() tells, keeps its select list and its sort
     * in the same way and is read for its first row, so the sort finds the
     * name it points at, and a sort the server refuses for get() is refused
     * here as well.
     *
     * @return bool                        True when at least one row matched, or when a statement that may fold its rows returns one
     * @throws LogicException              When no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, or a statement nested in this one is refused for one of these
     * @throws InvalidArgumentException    When an identifier is malformed, or an aggregate carries DISTINCT, a sort order or a separator it does not take
     * @throws DatabaseConfigException     When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException When the connection cannot be obtained
     * @throws DatabaseException           When the statement fails
     * @throws UnexpectedValueException    When the driver returns a value outside the types it contracts to
     */
    public function exists(): bool
    {
        $keepsList = ($this->unions === [] && $this->groupsRows()) || $this->sortsBySelectedName();
        $columns   = $keepsList ? null : [Expression::of('1')];

        return !$this->runReading($columns, 1, null, overFolds: true)->isEmpty();
    }

    /**
     * Tell whether this statement matches no row.
     *
     * The negation of exists(), including its reading under SKIP LOCKED and
     * of a statement that may fold its rows into one: one selecting only
     * aggregates returns its single row, so this answers false for it even
     * when nothing matches.
     *
     * @return bool                        True when nothing matched, unless the statement may fold its rows and so returns one
     * @throws LogicException              When no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, or a statement nested in this one is refused for one of these
     * @throws InvalidArgumentException    When an identifier is malformed, or an aggregate carries DISTINCT, a sort order or a separator it does not take
     * @throws DatabaseConfigException     When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException When the connection cannot be obtained
     * @throws DatabaseException           When the statement fails
     * @throws UnexpectedValueException    When the driver returns a value outside the types it contracts to
     */
    public function doesntExist(): bool
    {
        return !$this->exists();
    }

    /**
     * Add up one column over the rows this statement matches.
     *
     * The value arrives as any read of this statement does: MySQL and MariaDB
     * answer a SUM over an integer column with a DECIMAL, which PDO gives as a
     * string, so a total wider than a PHP int keeps every digit. Under
     * CastMode::Full that DECIMAL arrives as a BcMath\Number.
     *
     * Which type that is can differ between servers when the expression holds
     * a placeholder: MariaDB decides at prepare time, before the parameter's
     * type is known, and answers with a float. What each server returns for
     * which shape is measured in the database guide.
     *
     * A statement neither grouped nor combined that is sorted by a name its
     * select list gives, or by an expression while the select list gives a
     * name, is read in one of three ways, asked in this order. When its select
     * list holds an aggregate or an Expression, it is sent twice: as written
     * with LIMIT 0, so the server refuses what it refuses for execute(), and
     * then as the total with the sort left out, which
     * ConnectionManager::select() may send to a different server. Otherwise,
     * when each name the sort names renames a plain column, no output name
     * stands twice and nothing selects every column, the sort is rewritten to
     * those columns and the select list is replaced as above. Otherwise it
     * keeps its select list and its sort and reads the total as a window over
     * every row, OVER (), beside them, except that a total taken over an
     * Expression, which may carry DISTINCT that a window call cannot, is sent
     * twice as above. avg(), min() and max() read such a statement the same
     * way.
     *
     * @param  string|Expression                                   $column What to add up: a column name, or an expression to total
     * @return int|float|string|bool|DateTimeImmutable|Number|null The total, or null when nothing matched
     * @throws LogicException                                      When no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, a statement nested in this one is refused for one of these, or the statement groups its rows or is combined with others and the column is named with its table
     * @throws InvalidArgumentException                            When an identifier is malformed, or an aggregate carries DISTINCT, a sort order or a separator it does not take
     * @throws DatabaseConfigException                             When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException                         When the connection cannot be obtained
     * @throws DatabaseException                                   When the statement fails
     * @throws UnexpectedValueException                            When the driver returns a value outside the types it contracts to
     */
    public function sum(#[SensitiveParameter] string|Expression $column): int|float|string|bool|DateTimeImmutable|Number|null
    {
        return $this->aggregate('SUM', 'sum', $column);
    }

    /**
     * Average one column over the rows this statement matches.
     *
     * Rows holding null in the column are left out of both the total and the
     * count, so the average is taken over the rows that have a value. The
     * result arrives as sum() describes.
     *
     * @param  string|Expression                                   $column What to average: a column name, or an expression to average
     * @return int|float|string|bool|DateTimeImmutable|Number|null The average, or null when nothing matched
     * @throws LogicException                                      When no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, a statement nested in this one is refused for one of these, or the statement groups its rows or is combined with others and the column is named with its table
     * @throws InvalidArgumentException                            When an identifier is malformed, or an aggregate carries DISTINCT, a sort order or a separator it does not take
     * @throws DatabaseConfigException                             When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException                         When the connection cannot be obtained
     * @throws DatabaseException                                   When the statement fails
     * @throws UnexpectedValueException                            When the driver returns a value outside the types it contracts to
     */
    public function avg(#[SensitiveParameter] string|Expression $column): int|float|string|bool|DateTimeImmutable|Number|null
    {
        return $this->aggregate('AVG', 'avg', $column);
    }

    /**
     * Read the smallest value of one column over the rows this statement matches.
     *
     * MIN keeps the column's own type rather than producing a number of its
     * own, so a date column answers with a date and a text column with the
     * value that sorts first under the column's collation.
     *
     * @param  string|Expression                                   $column What to take the smallest of: a column name, or an expression
     * @return int|float|string|bool|DateTimeImmutable|Number|null The smallest value, or null when nothing matched
     * @throws LogicException                                      When no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, a statement nested in this one is refused for one of these, or the statement groups its rows or is combined with others and the column is named with its table
     * @throws InvalidArgumentException                            When an identifier is malformed, or an aggregate carries DISTINCT, a sort order or a separator it does not take
     * @throws DatabaseConfigException                             When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException                         When the connection cannot be obtained
     * @throws DatabaseException                                   When the statement fails
     * @throws UnexpectedValueException                            When the driver returns a value outside the types it contracts to
     */
    public function min(#[SensitiveParameter] string|Expression $column): int|float|string|bool|DateTimeImmutable|Number|null
    {
        return $this->aggregate('MIN', 'min', $column);
    }

    /**
     * Read the largest value of one column over the rows this statement matches.
     *
     * The counterpart of min(), including how it keeps the column's type.
     *
     * @param  string|Expression                                   $column What to take the largest of: a column name, or an expression
     * @return int|float|string|bool|DateTimeImmutable|Number|null The largest value, or null when nothing matched
     * @throws LogicException                                      When no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, a statement nested in this one is refused for one of these, or the statement groups its rows or is combined with others and the column is named with its table
     * @throws InvalidArgumentException                            When an identifier is malformed, or an aggregate carries DISTINCT, a sort order or a separator it does not take
     * @throws DatabaseConfigException                             When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException                         When the connection cannot be obtained
     * @throws DatabaseException                                   When the statement fails
     * @throws UnexpectedValueException                            When the driver returns a value outside the types it contracts to
     */
    public function max(#[SensitiveParameter] string|Expression $column): int|float|string|bool|DateTimeImmutable|Number|null
    {
        return $this->aggregate('MAX', 'max', $column);
    }

    /**
     * Run one aggregate call over the rows this statement matches.
     *
     * The select list is replaced by the call, so the server folds the rows
     * rather than sending them back, and the row window is dropped for the
     * reason count() drops it: LIMIT and OFFSET would apply to the single row
     * the call produces, so an offset would throw away the only answer.
     *
     * A statement that groups its rows is read as a table of its own, so the
     * call folds the rows execute() would return, one per group, and the
     * column is one of the names those rows come back under. Written beside
     * the GROUP BY, the call would be taken once per group, and the value for
     * the first group would be read as the whole.
     *
     * A statement neither grouped nor combined whose sort names a name its
     * select list gives, or is an Expression or a window call while the
     * select list gives one, is read as value() reads it when its select list
     * cannot fold its rows: with the sort rewritten to the columns the names
     * rename where it can be, and otherwise with the select list and the sort
     * kept and the call written as a window over every row, OVER (), one more
     * column of a single row read, null when no row comes back. A call over
     * an Expression is not written as a window, since the Expression may
     * carry DISTINCT, which neither server takes in a window call; it is read
     * as below instead. When its select list may fold its rows, as
     * mayFoldRows() tells, the call still folds the rows the conditions
     * match, as it does for such a statement left unsorted, since the sort
     * cannot change what it folds: the statement is first sent as written
     * with LIMIT 0, so the server refuses a sort or a select list it refuses
     * for execute() while reading no row and taking no lock, and the call is
     * then read with the sort left out. That makes two statements, which
     * ConnectionManager::select() may send to different servers. An error the
     * server raises only once it reads a row, such as a subquery in the
     * select list returning two rows, is not seen this way, as it is not for
     * an unsorted statement either.
     *
     * The lock is left alone. Under NOWAIT an aggregate reports the failure
     * rather than answering short — that swallowing is COUNT keeping its own
     * tally, as requireCountableLock() describes — so there is nothing here to
     * refuse. Under SKIP LOCKED the value covers the rows that were free to
     * take: one another session holds is passed over, so it is left out with
     * nothing in the answer saying so, the way count() reports what it could
     * take rather than what is there.
     *
     * @param  string                                              $function SQL function to call, as it is written
     * @param  string                                              $method   Name of the method being asked for
     * @param  string|Expression                                   $column   What to aggregate: a column name, or an expression
     * @return int|float|string|bool|DateTimeImmutable|Number|null Value the call produced, or null when nothing matched
     * @throws LogicException                                      When no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, a statement nested in this one is refused for one of these, or the statement groups its rows or is combined with others and the column is named with its table
     * @throws InvalidArgumentException                            When an identifier is malformed
     * @throws DatabaseConfigException                             When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException                         When the connection cannot be obtained
     * @throws DatabaseException                                   When the statement fails
     * @throws UnexpectedValueException                            When the driver returns a value outside the types it contracts to
     */
    private function aggregate(
        string $function,
        string $method,
        #[SensitiveParameter]
        string|Expression $column,
    ): int|float|string|bool|DateTimeImmutable|Number|null {
        if (\is_string($column)) {
            $this->requireReadableFromOutside($method, $column, true);
        }

        $call = $column instanceof Expression
            ? Expression::of($function . '(' . $column->sql() . ')', $column->bindings())
            : Expression::of($function . '(' . $this->grammar->quoteIdentifier($column) . ')');

        if ($this->foldsAndSortsBySelectedName()) {
            return $this->aggregateLeavingSortOut($call);
        }

        $replaceable = $this->replaceableBesideSort();

        if ($replaceable === null) {
            // What an Expression holds is not read, and a window call cannot
            // carry DISTINCT on either server, so only a column is written as one.
            return $column instanceof Expression ? $this->aggregateLeavingSortOut($call) : $this->aggregateBesideSelectList($call);
        }

        $row = $replaceable->runReading([$call], null, null, overGroups: true)->first();

        // The select list held one call, so the row holds one value. Reading it
        // by position rather than by name keeps this working for a call written
        // over a qualified column, which comes back keyed as it was written.
        return array_values($row ?? [])[0] ?? null;
    }

    /**
     * Run an aggregate call over the matched rows of a statement whose select list may fold them, with the sort left out.
     *
     * The statement is sent as written with LIMIT 0 first, so the server
     * judges its sort and select list as it does for execute() while reading
     * no row and taking no lock; aggregate() says why the call is then read
     * without the sort.
     *
     * @param  Expression                                          $call Aggregate call to read
     * @return int|float|string|bool|DateTimeImmutable|Number|null Value the call produced, or null when nothing matched
     * @throws LogicException                                      When the statement is refused before it is sent, as runReading() describes
     * @throws InvalidArgumentException                            When an identifier is malformed
     * @throws DatabaseConfigException                             When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException                         When the connection cannot be obtained
     * @throws DatabaseException                                   When the statement fails
     * @throws UnexpectedValueException                            When the driver returns a value outside the types it contracts to
     */
    private function aggregateLeavingSortOut(Expression $call): int|float|string|bool|DateTimeImmutable|Number|null
    {
        $this->runReading(null, 0, null);

        $unsorted         = clone $this;
        $unsorted->orders = [];

        return array_values($unsorted->runReading([$call], null, null)->first() ?? [])[0] ?? null;
    }

    /**
     * Run an aggregate call as a window beside the select list and the sort it keeps.
     *
     * The call is written as one more column, OVER (), so every row the
     * conditions match is folded whatever the sort, and one row is read.
     *
     * @param  Expression                                          $call Aggregate call to read
     * @return int|float|string|bool|DateTimeImmutable|Number|null Value the call produced, or null when nothing matched
     * @throws LogicException                                      When the statement is refused before it is sent, as runReading() describes
     * @throws InvalidArgumentException                            When an identifier or a name is malformed
     * @throws DatabaseConfigException                             When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException                         When the connection cannot be obtained
     * @throws DatabaseException                                   When the statement fails
     * @throws UnexpectedValueException                            When the driver returns a value outside the types it contracts to
     */
    private function aggregateBesideSelectList(Expression $call): int|float|string|bool|DateTimeImmutable|Number|null
    {
        $window = new SelectedColumn(Expression::of($call->sql() . ' OVER ()', $call->bindings()), self::AGGREGATE_ALIAS);
        $kept   = $this->runReading([...$this->columns, $window], 1, null)->first();

        return $kept === null ? null : ($kept[self::AGGREGATE_ALIAS] ?? null);
    }

    /**
     * Read one column across every matching row.
     *
     * With a key column, the two columns are read together and the first keys
     * the second; later rows overwrite earlier ones on a repeated key, as
     * Result::toMap() does. The select list is replaced by the columns named
     * here, so a builder that names other columns does not send them, except
     * for a statement whose sort needs its select list: that one is read as
     * value() describes, with the select list and the sort kept and the
     * columns named here read after them, so every column is sent.
     *
     * @param  string                                                                $valueColumn Column whose values are returned
     * @param  string|null                                                           $keyColumn   Column whose values key them, or null for a list
     * @return array<array-key, int|float|string|bool|DateTimeImmutable|Number|null> Values, keyed when a key column was given
     * @throws LogicException                                                        When no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, a statement nested in this one is refused for one of these, or the statement is combined with others and a column is named with its table
     * @throws InvalidArgumentException                                              When an identifier is malformed, an aggregate carries DISTINCT, a sort order or a separator it does not take, or the two columns come back under one name
     * @throws DatabaseConfigException                                               When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException                                           When the connection cannot be obtained
     * @throws DatabaseException                                                     When the statement fails
     * @throws UnexpectedValueException                                              When the driver returns a value outside the types it contracts to, or the key column holds a value that cannot be an array key
     */
    public function pluck(string $valueColumn, ?string $keyColumn = null): array
    {
        $this->requireReadableFromOutside('pluck', $valueColumn, false);

        if ($keyColumn !== null) {
            $this->requireReadableFromOutside('pluck', $keyColumn, false);
        }

        $plucked = [];

        foreach ($this->pluckedRows($valueColumn, $keyColumn) as $row) {
            // Read by position for the same reason value() does: a column
            // written as `users`.`name` comes back keyed as name.
            $values = array_values($row);

            if ($keyColumn === null) {
                $plucked[] = $values[0] ?? null;

                continue;
            }

            if (!\array_key_exists(1, $values)) {
                // The server labelled both columns the same, so the driver
                // folded them into one and there is no value left to key.
                throw new InvalidArgumentException(
                    'Columns "' . $keyColumn . '" and "' . $valueColumn
                        . '" came back under one name, so there is no value to key.',
                );
            }

            $key = $values[0];

            if (!\is_int($key) && !\is_string($key)) {
                throw new UnexpectedValueException(
                    'Column "' . $keyColumn . '" holds ' . get_debug_type($key) . ', which cannot key an array.',
                );
            }

            $plucked[$key] = $values[1];
        }

        return $plucked;
    }

    /**
     * Read the rows pluck() takes its values from: the key column first when there is one, then the value column.
     *
     * The select list is replaced by the two columns, or, when the sort needs
     * the select list, as replaceableBesideSort() tells, kept with the two
     * columns read after it under names of their own and taken back out by
     * those names.
     *
     * @param  string                                                                      $valueColumn Column whose values are returned
     * @param  string|null                                                                 $keyColumn   Column whose values key them, or null for a list
     * @return list<array<array-key, int|float|string|bool|DateTimeImmutable|Number|null>> Rows holding the key, if any, and then the value
     * @throws LogicException                                                              When the statement is refused before it is sent, as runReading() describes
     * @throws InvalidArgumentException                                                    When an identifier or a name is malformed
     * @throws DatabaseConfigException                                                     When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException                                                 When the connection cannot be obtained
     * @throws DatabaseException                                                           When the statement fails
     * @throws UnexpectedValueException                                                    When the driver returns a value outside the types it contracts to
     */
    private function pluckedRows(string $valueColumn, ?string $keyColumn): array
    {
        $replaceable = $this->replaceableBesideSort();

        if ($replaceable !== null) {
            $columns = $keyColumn === null ? [$valueColumn] : [$keyColumn, $valueColumn];

            return $replaceable->runReading($columns, $this->limit, $this->offset)->asArray();
        }

        $valueAlias = $this->nameBesideSelectList(self::VALUE_ALIAS);
        $keyAlias   = $this->nameBesideSelectList(self::KEY_ALIAS);
        $read       = $keyColumn === null
            ? [new SelectedColumn($valueColumn, $valueAlias)]
            : [new SelectedColumn($keyColumn, $keyAlias), new SelectedColumn($valueColumn, $valueAlias)];
        $rows       = [];

        foreach ($this->runReading([...$this->columns, ...$read], $this->limit, $this->offset)->asArray() as $kept) {
            $rows[] = $keyColumn === null
                ? [$kept[$valueAlias] ?? null]
                : [$kept[$keyAlias] ?? null, $kept[$valueAlias] ?? null];
        }

        return $rows;
    }

    /**
     * Read one page of rows, and count how many there are in all.
     *
     * Two statements go out: the page, and a COUNT over the same conditions.
     * They cannot be one, because the count has to see past the window the page
     * is cut from. Rows written between the two are therefore in one number and
     * not the other; Paginator says what that means for the page numbers it
     * works out.
     *
     * For a statement that groups its rows, the page holds groups and the
     * total counts them, as count() describes. A statement whose select list
     * may fold its rows into one is counted the way count() counts it too.
     *
     * @param  int                         $perPage Most rows the page carries
     * @param  int                         $page    1-based number of the page to read
     * @return Paginator                   The page, with the size of the set it came from
     * @throws LogicException              When no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, a statement nested in this one is refused for one of these, a row window is already set, or the rows are held with NOWAIT
     * @throws InvalidArgumentException    When the page size or number is below one, an identifier is malformed, or an aggregate carries DISTINCT, a sort order or a separator it does not take
     * @throws DatabaseConfigException     When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException When the connection cannot be obtained
     * @throws DatabaseException           When either statement fails
     * @throws UnexpectedValueException    When the driver returns a value outside the types it contracts to
     */
    public function paginate(int $perPage, int $page): Paginator
    {
        $this->requireNoRowWindow('paginate');

        if ($perPage < 1) {
            throw new InvalidArgumentException('paginate() reads at least one row per page, got ' . $perPage . '.');
        }

        if ($page < 1) {
            throw new InvalidArgumentException('paginate() counts pages from 1, got ' . $page . '.');
        }

        // Asked before the page goes out rather than left to count(): the page
        // would otherwise take its locks and only then be told the count cannot
        // be had, leaving the caller holding rows for a statement that failed.
        $this->requireCountableLock('paginate');

        $items = $this->runReading(null, $perPage, ($page - 1) * $perPage);

        // count() rather than a COUNT written here, so the check that the
        // server answered with an integer is not two things that have to agree.
        return new Paginator($items, $this->count(), $perPage, $page);
    }

    /**
     * Walk the matching rows a batch at a time, cut by position.
     *
     * Each batch is a statement of its own reading the next $size rows, so the
     * whole set never has to be held at once. What the batches are is decided
     * per statement rather than up front: a row written or removed while the
     * walk is running shifts every later position, so the same row can be seen
     * twice or missed. chunkById() does not have that problem and is the one to
     * reach for unless the order has to be the builder's own.
     *
     * The callback is given the batch and its 0-based number, and returning
     * false from it stops the walk.
     *
     * @param  int                         $size     Most rows a batch carries
     * @param  callable                    $callback Given (Result $batch, int $index); returning false stops the walk
     * @return bool                        False when the callback stopped the walk, true when the rows ran out
     * @throws LogicException              When no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, a statement nested in this one is refused for one of these, or a row window is already set
     * @throws InvalidArgumentException    When the batch size is below one, an identifier is malformed, or an aggregate carries DISTINCT, a sort order or a separator it does not take
     * @throws DatabaseConfigException     When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException When the connection cannot be obtained
     * @throws DatabaseException           When a statement fails
     * @throws UnexpectedValueException    When the driver returns a value outside the types it contracts to
     */
    public function chunk(int $size, callable $callback): bool
    {
        $this->requireNoRowWindow('chunk');
        $this->requireBatchSize($size);

        $offset = 0;
        $index  = 0;

        while (true) {
            $batch = $this->runReading(null, $size, $offset);

            if ($batch->isEmpty()) {
                return true;
            }

            if ($callback($batch, $index) === false) {
                return false;
            }

            if ($batch->count() < $size) {
                // The server had nothing more to give, so asking again would
                // only cost a round trip to learn the same thing.
                return true;
            }

            $offset += $size;
            $index++;
        }
    }

    /**
     * Walk the matching rows a batch at a time, cut by a column's value.
     *
     * Each batch asks for the rows whose $column is above the highest one the
     * last batch saw, sorted by that column. Nothing is addressed by position,
     * so rows written or removed while the walk is running do not shift the
     * batches that follow — which is why this is the one to reach for on a set
     * being written to.
     *
     * The column has to hold a distinct value per row for the walk to be
     * complete: rows sharing the value the batch ended on are above nothing and
     * are stepped over. A primary key is the usual choice, and is the default.
     *
     * A statement that groups its rows is read as a table of its own, and the
     * cursor walks the rows that come back, one per group. Written on the
     * grouped statement itself, the cursor would be a condition read before
     * the rows are grouped, and would cut the rows going into the groups
     * instead. The rule above then applies to the groups: over several
     * grouping terms, walking one of them steps over every group sharing the
     * value a batch ended on, so walk a column that is distinct per group, or
     * walk with chunk().
     *
     * The callback is given the batch and its 0-based number, and returning
     * false from it stops the walk.
     *
     * @param  int                         $size     Most rows a batch carries
     * @param  callable                    $callback Given (Result $batch, int $index); returning false stops the walk
     * @param  string                      $column   Column to walk by; has to be selected and to hold a value per row
     * @return bool                        False when the callback stopped the walk, true when the rows ran out
     * @throws LogicException              When no table has been named, a group of conditions, of ON conditions or of HAVING conditions was left open, a join carries no ON condition or goes by a name both servers are certain to refuse, an offset has no limit, the set of an IN test carries a limit, a union holds a lock, a sort or a WITH clause it cannot carry, a statement named in a WITH clause carries one of its own, a window's RANGE frame has an offset without exactly one sort term, a statement nested in this one is refused for one of these, a row window or a sort is already set, or the statement groups its rows or is combined with others and the column is named with its table
     * @throws InvalidArgumentException    When the batch size is below one, an identifier is malformed, or an aggregate carries DISTINCT, a sort order or a separator it does not take
     * @throws DatabaseConfigException     When the pool name is not defined or its replica_selector is not registered
     * @throws DatabaseConnectionException When the connection cannot be obtained
     * @throws DatabaseException           When a statement fails
     * @throws UnexpectedValueException    When the walked column is absent from the rows or holds no value, or the driver returns a value outside the types it contracts to
     */
    public function chunkById(int $size, callable $callback, string $column = 'id'): bool
    {
        $this->requireNoRowWindow('chunkById');
        $this->requireBatchSize($size);
        $this->requireReadableFromOutside('chunkById', $column, true);

        if ($this->orders !== []) {
            throw new LogicException(
                'chunkById() sorts by "' . $column . '" to walk the rows, so a sort already on the builder'
                    . ' would either come first and break the walk, or come second and never be reached.'
                    . ' Drop the orderBy() call, or walk the rows with chunk().',
            );
        }

        $above = null;
        $index = 0;

        while (true) {
            $batch = $this->runReading(
                null,
                $size,
                null,
                $above === null ? null : $this->grammar->comparison($column, '>', $above),
                new Order($column),
                overGroups: true,
            );

            $rows = $batch->asArray();

            if ($rows === []) {
                return true;
            }

            // Read before the callback rather than after it: a column that was
            // never selected is a mistake in the chain, and finding it out only
            // once a batch has been handed over means the callback has already
            // done its work for a walk that cannot go on.
            $above = $this->valueWalked($rows[array_key_last($rows)], $column);

            if ($callback($batch, $index) === false) {
                return false;
            }

            if (\count($rows) < $size) {
                return true;
            }

            $index++;
        }
    }

    /**
     * Read the value the next batch has to start above.
     *
     * Given the last row of the batch, which the sort put highest. A row
     * without the column, or with no value in it, would leave the walk with
     * nothing to compare against and every later batch empty, so neither is
     * passed over quietly.
     *
     * @param  array<array-key, int|float|string|bool|DateTimeImmutable|Number|null> $row    Last row of the batch just walked
     * @param  string                                                                $column Column being walked by
     * @return int|float|string                                                      Highest value the batch reached
     * @throws UnexpectedValueException                                              When the column is absent from the row, or holds null
     */
    private function valueWalked(array $row, string $column): int|float|string
    {
        // A column written as `users`.`id` comes back keyed as id, the same
        // reason value() and pluck() do not look it up as written.
        $position = strrpos($column, '.');
        $key      = $position === false ? $column : substr($column, $position + 1);

        if (!\array_key_exists($key, $row)) {
            throw new UnexpectedValueException(
                'chunkById() walks by "' . $column . '", which is not among the columns read ('
                    . implode(', ', array_keys($row)) . '). Select it, or walk by one of them.',
            );
        }

        $value = $row[$key];

        if ($value === null) {
            throw new UnexpectedValueException(
                'chunkById() walks by "' . $column . '", and a row came back with no value in it. Nothing'
                    . ' compares above null, so the walk would stop there and leave the rest unseen. Walk by'
                    . ' a column that holds a value per row.',
            );
        }

        // The cursor is bound into the next statement, so it has to be a value
        // PDO can bind. A cast mode turns some columns into objects and bools,
        // which the walk cannot carry from one batch to the next.
        if (!\is_int($value) && !\is_float($value) && !\is_string($value)) {
            throw new UnexpectedValueException(
                'chunkById() walks by "' . $column . '", and the cast mode in effect turns it into '
                    . get_debug_type($value) . '. The walk binds this value into the statement that reads the'
                    . ' next batch, so it has to be an int, a float or a string. Walk by a column the casts leave'
                    . ' alone, or read this statement under CastMode::Off.',
            );
        }

        return $value;
    }

    /**
     * Refuse a walk over a builder that already addresses a slice of the rows.
     *
     * The walks below set the window per batch, so one already on the builder
     * cannot also apply. Dropping it quietly would change which rows are walked
     * without saying so, which is the one outcome worth an exception here.
     *
     * @param  string         $method Name of the walk being asked for
     * @return void
     * @throws LogicException When a limit or an offset is already set
     */
    private function requireNoRowWindow(string $method): void
    {
        if ($this->limit === null && $this->offset === null) {
            return;
        }

        throw new LogicException(
            $method . '() addresses the rows a batch at a time, so it sets the limit and offset itself and'
                . ' cannot keep the ones already on this builder. Drop the limit()/offset() call, or read'
                . ' that slice on its own with execute().',
        );
    }

    /**
     * Hold the HAVING clause at the depth the callback finds it.
     *
     * @return int Floor that was in force before the callback was handed over
     */
    protected function enterCallbackScope(): int
    {
        $outerScope        = $this->havingFloor;
        $this->havingFloor = $this->openHavingGroups;

        return $outerScope;
    }

    /**
     * Put back the depth that stood before the callback was handed over.
     *
     * A group the callback left open is closed for it, so the depth is what it
     * was before it ran and a later close cannot take a group it did not open.
     * The mistake itself is remembered and reported when the statement is
     * compiled.
     *
     * @param  int  $outerScope Floor enterCallbackScope() answered with
     * @return void
     */
    protected function leaveCallbackScope(int $outerScope): void
    {
        $depth = $this->havingFloor;

        $this->havingLeftOpenInCallback = $this->havingLeftOpenInCallback || $this->openHavingGroups !== $depth;
        $this->havingFloor              = $outerScope;

        // Counted down on a local rather than read back off the property each
        // time. Both forms close the same groups, but with the property as the
        // condition, dropping the call inside leaves the loop with nothing to
        // end it, and a mutation that hangs is reported as a timeout instead of
        // as the failure the test below it already names.
        for ($open = $this->openHavingGroups; $open > $depth; $open--) {
            $this->closeHavingGroup();
        }
    }

    /**
     * Record the opening of a group of HAVING conditions.
     *
     * @param  Conjunction $conjunction How the group joins to what precedes it
     * @return static      This builder
     */
    private function openHavingGroup(Conjunction $conjunction): static
    {
        $this->having[] = new GroupBoundary(GroupEdge::Open, $conjunction);
        $this->openHavingGroups++;

        return $this;
    }

    /**
     * Record the closing of the group of HAVING conditions opened last.
     *
     * Refused here rather than when the statement is compiled, for the reason
     * BuilderWhere gives: a close with nothing to close is a mistake in the
     * chain, and the line that made it is still the line being executed.
     *
     * Inside a callback the refusal starts at the depth the callback found, as
     * it does on the WHERE clause. $havingFloor says why.
     *
     * @return static         This builder
     * @throws LogicException When no group is open, or the open group was not opened by the code closing it
     */
    private function closeHavingGroup(): static
    {
        if ($this->openHavingGroups <= $this->havingFloor) {
            throw new LogicException(
                $this->openHavingGroups === 0
                    ? 'No group of HAVING conditions is open, so there is nothing to close.'
                    : 'This group of HAVING conditions was opened outside the callback holding the builder,'
                        . ' so the callback cannot close it.',
            );
        }

        $this->having[] = new GroupBoundary(GroupEdge::Close);
        $this->openHavingGroups--;

        return $this;
    }

    /**
     * Read what the having methods were given and record it.
     *
     * The number of arguments is what tells the two shapes apart rather than
     * the type of the second one, for the reason BuilderWhere gives: a caller
     * comparing against a value that happens to spell an operator means that
     * value.
     *
     * @param  Conjunction                                      $conjunction   How what is added joins to what precedes it
     * @param  string|Expression                                $column        Column or aggregate to compare
     * @param  string|int|float|bool|Expression|ColumnName|null $operator      Operator when a value follows, otherwise the value itself
     * @param  string|int|float|bool|Expression|ColumnName|null $value         Value to compare against, when an operator was given
     * @param  int                                              $argumentCount Number of arguments the caller passed
     * @return static                                           This builder
     * @throws InvalidArgumentException                         When a column stands alone, the operator is not a string or a supported comparison, or null stands where the operator cannot read it
     */
    private function addHaving(
        Conjunction $conjunction,
        string|Expression $column,
        string|int|float|bool|Expression|ColumnName|null $operator,
        string|int|float|bool|Expression|ColumnName|null $value,
        int $argumentCount,
    ): static {
        if ($argumentCount < 2) {
            throw new InvalidArgumentException(
                'A comparison needs something to compare against, but only a column was given.'
                . ' Pass a value, or an operator and a value.',
            );
        }

        if ($argumentCount < 3) {
            $this->having[] = $this->grammar->comparison($column, '=', $operator, $conjunction);

            return $this;
        }

        if (!\is_string($operator)) {
            throw new InvalidArgumentException(
                'A comparison operator must be a string, got ' . get_debug_type($operator) . '.',
            );
        }

        $this->having[] = $this->grammar->comparison($column, $operator, $value, $conjunction);

        return $this;
    }

    /**
     * Refuse a chain that opened a group of HAVING conditions and never closed it.
     *
     * @return void
     * @throws LogicException When a group is still open
     */
    private function requireHavingGroupsClosed(): void
    {
        if ($this->havingLeftOpenInCallback) {
            throw new LogicException(
                'A callback opened a group of HAVING conditions and returned without closing it.'
                . ' Close it inside the callback.',
            );
        }

        if ($this->openHavingGroups > 0) {
            throw new LogicException(
                'A group of HAVING conditions was opened and not closed; call havingClose() '
                . $this->openHavingGroups . ' more time' . ($this->openHavingGroups === 1 ? '' : 's') . '.',
            );
        }
    }

    /**
     * Tell whether this statement's select list may fold its rows into one.
     *
     * An aggregate written on its own, or under a name, folds every row the
     * conditions match into one, and returns that row even when nothing
     * matches. What an Expression or selectRaw() writes is not read, so one of
     * those counts as well: whatever it does, reading the statement as a table
     * of its own returns what execute() returns. Column names, window calls and
     * statements in the select list leave one row per match, so a statement
     * holding only those does not count.
     *
     * A grouped statement is groupsRows()' to answer for, so it does not count
     * here.
     *
     * @return bool True when the select list holds an aggregate or an expression and nothing groups the rows
     */
    private function mayFoldRows(): bool
    {
        if ($this->groupsRows()) {
            return false;
        }

        foreach ($this->columns as $column) {
            $selected = $column instanceof SelectedColumn ? $column->source : $column;

            if ($selected instanceof FunctionCall || $selected instanceof Expression) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tell whether this statement sorts by something only its select list explains.
     *
     * A sort term naming a name the select list gives, or written as an
     * expression or a window call that may name one, is left pointing at
     * nothing once a shortcut replaces the select list, and both servers
     * refuse it with 1054 where execute() runs. Only a statement the
     * shortcuts would otherwise read directly is asked about: a combined,
     * grouped or folding one is read as a table of its own, which keeps the
     * select list already.
     *
     * A name with a table in front is the table's column, never one the select
     * list gives. Names are matched without regard to case, as both servers
     * match them.
     *
     * @return bool True when the select list gives a name and a sort term names one of them or is an expression
     */
    private function sortsBySelectedName(): bool
    {
        if ($this->unions !== [] || $this->groupsRows() || $this->mayFoldRows()) {
            return false;
        }

        return $this->sortNamesSelection();
    }

    /**
     * Tell whether this statement's select list may fold its rows and its sort names a name that list gives.
     *
     * The counterpart of sortsBySelectedName() for the statements it leaves
     * out because mayFoldRows() holds. count() and exists() read those as a
     * table of their own; the shortcuts that read a column, which may be one
     * the select list does not give, are asked about them here.
     *
     * @return bool True when the select list may fold its rows, nothing groups or combines them, and a sort term names one of its names or is an expression
     */
    private function foldsAndSortsBySelectedName(): bool
    {
        return $this->unions === [] && $this->mayFoldRows() && $this->sortNamesSelection();
    }

    /**
     * Pick the statement whose select list a shortcut reading one column may replace.
     *
     * A statement neither of sortsBySelectedName() and
     * foldsAndSortsBySelectedName() asks about is that statement as it is.
     * One whose sort sortWithColumnsForAliases() can rewrite is a copy with
     * the sort rewritten. Any other needs its select list to explain its
     * sort, so there is none, and the shortcut keeps the list.
     *
     * @return static|null              The statement to read with the select list replaced, or null when the select list has to stay
     * @throws InvalidArgumentException When a column name in the select list is malformed
     */
    private function replaceableBesideSort(): ?static
    {
        if ($this->foldsAndSortsBySelectedName()) {
            return null;
        }

        if (!$this->sortsBySelectedName()) {
            return $this;
        }

        $orders = $this->sortWithColumnsForAliases();

        if ($orders === null) {
            return null;
        }

        $rewritten         = clone $this;
        $rewritten->orders = $orders;

        return $rewritten;
    }

    /**
     * Tell whether a sort term names a name the select list gives, or is an expression.
     *
     * @return bool True when the select list gives a name and a sort term names one of them or is an expression
     */
    private function sortNamesSelection(): bool
    {
        $aliases = $this->selectedAliases();

        if ($aliases === []) {
            return false;
        }

        foreach ($this->orders as $order) {
            if (!\is_string($order->column) || isset($aliases[self::nameKey($order->column)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rewrite the sort with each name the select list gives replaced by the column it renames.
     *
     * Possible only when the server would read every such name the same way
     * once it is gone: each one the sort names renames a plain column, no
     * output name of the select list stands twice, and nothing in it stands
     * for every column, whose names cannot be told here. Otherwise the server
     * may find the name ambiguous where execute() runs, or read a different
     * column, so the sort is left for count() to keep as written.
     *
     * @return list<Order>|null         The rewritten sort, or null when it cannot be rewritten
     * @throws InvalidArgumentException When a column name in the select list is malformed
     */
    private function sortWithColumnsForAliases(): ?array
    {
        if (!$this->namesEveryColumnOnce()) {
            return null;
        }

        $aliases = $this->selectedAliases();
        $orders  = [];

        foreach ($this->orders as $order) {
            if (!\is_string($order->column)) {
                return null;
            }

            $source = $aliases[self::nameKey($order->column)] ?? $order->column;

            if (!\is_string($source)) {
                return null;
            }

            $orders[] = new Order($source, $order->direction);
        }

        return $orders;
    }

    /**
     * Tell whether every column of the select list comes back under a name of its own that can be told here.
     *
     * A column written as `*` or `t.*` brings names that cannot be told
     * without the table, and two columns under one name, compared without
     * regard to case, leave a sort by that name ambiguous. A window call
     * written without a name comes back under its own text, which no alias
     * the sort names is expected to repeat, so it is passed over.
     *
     * @return bool                     True when no output name stands twice and nothing stands for every column
     * @throws InvalidArgumentException When a column name is malformed
     */
    private function namesEveryColumnOnce(): bool
    {
        $names = [];

        foreach ($this->columns as $column) {
            $name = match (true) {
                $column instanceof SelectedColumn => $column->alias,
                \is_string($column)               => self::lastSegment($column),
                default                           => null,
            };

            if ($name === null) {
                continue;
            }

            if ($name === '*' || isset($names[self::nameKey($name)])) {
                return false;
            }

            $names[self::nameKey($name)] = $name;
        }

        return true;
    }

    /**
     * Pick a name for a column a shortcut adds after the select list, one the select list does not already give.
     *
     * A sort naming a name the select list gives would find two columns
     * under it once the added column took the same name, and both servers
     * refuse that as ambiguous where execute() runs. So the name is the one
     * asked for when no column of the select list comes back under it, and
     * otherwise that name with the first free number appended. Names are
     * compared without regard to case. Only names a column alias or a column
     * written as a string gives are seen: names a column written as `*` or
     * `t.*` brings cannot be told without the table, and the name an
     * Expression or a call selected without an alias comes back under is not
     * read, so a column of the same name from either is not seen here.
     *
     * @param  string                   $name Name the shortcut would use
     * @return string                   A name no aliased or string column of the select list comes back under
     * @throws InvalidArgumentException When a column name in the select list is malformed
     */
    private function nameBesideSelectList(string $name): string
    {
        $taken = [];

        foreach ($this->columns as $column) {
            $given = match (true) {
                $column instanceof SelectedColumn => $column->alias,
                \is_string($column)               => self::lastSegment($column),
                default                           => null,
            };

            if ($given !== null) {
                $taken[self::nameKey($given)] = $given;
            }
        }

        $free = $name;

        for ($suffix = 2; isset($taken[self::nameKey($free)]); $suffix++) {
            $free = $name . '_' . $suffix;
        }

        return $free;
    }

    /**
     * Collect the names the select list gives, each with what it renames.
     *
     * Of a name given twice the last is kept; a statement giving one twice is
     * never rewritten, so which one stands does not reach the SQL.
     *
     * @return array<string, string|Expression|SubQuery|WindowExpression|FunctionCall> What each name renames, keyed by the name as nameKey() reads it
     */
    private function selectedAliases(): array
    {
        $aliases = [];

        foreach ($this->columns as $column) {
            if ($column instanceof SelectedColumn) {
                $aliases[self::nameKey($column->alias)] = $column->source;
            }
        }

        return $aliases;
    }

    /**
     * Read a name the way both servers compare column names: without regard to case.
     *
     * A qualified name reads as no name the select list gives, since the key
     * keeps its dot and an alias holds none.
     *
     * @param  string $name Column name or alias
     * @return string The name to compare by
     */
    private static function nameKey(string $name): string
    {
        return mb_strtolower($name);
    }

    /**
     * Read the name a column written as a string comes back under.
     *
     * @param  string                   $column Column as written in the select list
     * @return string                   Its last segment, or `*` for every column
     * @throws InvalidArgumentException When the identifier is malformed
     */
    private static function lastSegment(string $column): string
    {
        $segments = IdentifierQuoter::split($column);

        return $segments[array_key_last($segments)];
    }

    /**
     * Tell whether this statement folds its rows into groups.
     *
     * A HAVING clause with no GROUP BY counts here as well. Over an aggregate
     * select list it folds the rows into a single group; over plain columns
     * both servers read it row by row. Reading the rows from outside answers
     * for either, so which one applies does not have to be told apart. A
     * parenthesis with nothing in it does not count: it is dropped before the
     * clause is written, as requireWhereUnderStrictMode() reads the WHERE
     * clause.
     *
     * Only asked of a statement combined with no other: the callers take the
     * union path first, which already reads the combined rows as a table of
     * their own whether the first statement groups or not.
     *
     * @return bool True when the rows reach the caller as groups
     */
    private function groupsRows(): bool
    {
        if ($this->groupings !== []) {
            return true;
        }

        foreach ($this->having as $part) {
            if (!$part instanceof GroupBoundary) {
                return true;
            }
        }

        return false;
    }

    /**
     * Refuse a count over rows this statement holds with NOWAIT.
     *
     * MySQL swallows the NOWAIT abort inside a COUNT and answers with the rows
     * it had counted before it reached the held one, so what comes back is a
     * plausible number rather than an error: holding the first row of the scan
     * answers 0, and holding the last answers one less than the true count.
     * Whether the statement takes that path depends on the plan, and a SUM over
     * the same scan does fail, so this is COUNT keeping its own tally rather
     * than aggregates in general. MariaDB reports the failure properly, but the
     * refusal covers both so the same code means the same thing on either.
     *
     * @param  string         $method Name of the method being asked for
     * @return void
     * @throws LogicException When the rows are held with NOWAIT
     */
    private function requireCountableLock(string $method): void
    {
        if ($this->lock !== RowLock::UpdateNoWait) {
            return;
        }

        throw new LogicException(
            $method . '() cannot count rows held with NOWAIT. MySQL swallows the abort inside a COUNT and'
                . ' answers with the rows it reached before the held one, so the number looks ordinary and'
                . ' nothing says it is short. Count the rows of get(), or take the lock without NOWAIT.',
        );
    }

    /**
     * Refuse a batch that could not carry a row.
     *
     * @param  int                      $size Batch size asked for
     * @return void
     * @throws InvalidArgumentException When the size is below one
     */
    private function requireBatchSize(int $size): void
    {
        if ($size < 1) {
            throw new InvalidArgumentException('Batch size must be at least 1, got ' . $size . '.');
        }
    }
}
