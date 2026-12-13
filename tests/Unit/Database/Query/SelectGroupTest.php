<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Database\Query;

use BcMath\Number;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PDO;
use Pdo\Sqlite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sloop\Database\Connection;
use Sloop\Database\Exception\DatabaseException;
use Sloop\Database\LoggingOptions;
use Sloop\Database\Query\Delete;
use Sloop\Database\Query\Expression;
use Sloop\Database\Query\Select;
use Sloop\Database\Result;
use Sloop\Tests\Support\ThrowsAssertions;

final class SelectGroupTest extends TestCase
{
    use ThrowsAssertions;

    private Connection $connection;

    /** @var list<int> */
    private array $batchSizes = [];

    /** @var list<array<array-key, int|float|string|bool|DateTimeImmutable|Number|null>> */
    private array $walked = [];

    protected function setUp(): void
    {
        $sqlite = new Sqlite('sqlite::memory:', null, null, [
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $sqlite->createFunction('version', static fn (): string => '8.0.37');
        $sqlite->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, status TEXT NOT NULL)');
        $sqlite->exec("INSERT INTO orders (id, user_id, status) VALUES (1, 10, 'paid'),"
            . " (2, 20, 'paid'), (3, 30, 'open')");

        $this->connection = new Connection($sqlite, 'group_test');
    }

    private function select(): Select
    {
        return $this->connection->select('user_id')->from('orders');
    }

    private function attachLogger(): TestHandler
    {
        $handler = new TestHandler();
        $this->connection->setLogger(new Logger('database', [$handler]), new LoggingOptions(logAllQueries: true));

        return $handler;
    }

    private function loggedSql(TestHandler $handler): string
    {
        $records = $handler->getRecords();
        $this->assertNotSame([], $records, 'the connection logged no query');

        $last = end($records);
        $this->assertNotFalse($last);

        $sql = $last->context['sql'] ?? null;
        $this->assertIsString($sql);

        return $sql;
    }

    public function testGroupByWritesTheClause(): void
    {
        $select = $this->select()->groupBy('user_id');

        $this->assertSame('SELECT `user_id` FROM `orders` GROUP BY `user_id`', $select->toSql());
    }

    public function testGroupByTakesSeveralColumnsAtOnce(): void
    {
        $select = $this->select()->groupBy('user_id', 'status');

        $this->assertStringContainsString('GROUP BY `user_id`, `status`', $select->toSql());
    }

    public function testGroupByAddsToWhatEarlierCallsCollected(): void
    {
        $select = $this->select()->groupBy('user_id')->groupBy('status');

        $this->assertStringContainsString('GROUP BY `user_id`, `status`', $select->toSql());
    }

    public function testGroupByTakesAnExpression(): void
    {
        $select = $this->select()->groupBy(Expression::of('YEAR(created_at)'));

        $this->assertStringContainsString('GROUP BY YEAR(created_at)', $select->toSql());
    }

    public function testGroupByWithoutArgumentsChangesNothing(): void
    {
        $select = $this->select()->groupBy();

        $this->assertStringNotContainsString('GROUP BY', $select->toSql());
    }

    public function testHavingWritesTheClauseAfterGroupBy(): void
    {
        $select = $this->select()
            ->groupBy('user_id')
            ->having(Expression::of('COUNT(*)'), '>', 5);

        $this->assertSame(
            'SELECT `user_id` FROM `orders` GROUP BY `user_id` HAVING COUNT(*) > ?',
            $select->toSql(),
        );
    }

    public function testHavingTakesTwoArgumentsAsAnEqualityComparison(): void
    {
        $select = $this->select()->groupBy('status')->having('status', 'paid');

        $this->assertStringContainsString('HAVING `status` = ?', $select->toSql());
    }

    public function testAndHavingAndOrHavingJoinTheConditionsTheyAdd(): void
    {
        $select = $this->select()
            ->groupBy('user_id')
            ->having(Expression::of('COUNT(*)'), '>', 5)
            ->andHaving(Expression::of('SUM(total)'), '>', 100)
            ->orHaving('user_id', '<', 10);

        $this->assertStringContainsString(
            'HAVING COUNT(*) > ? AND SUM(total) > ? OR `user_id` < ?',
            $select->toSql(),
        );
    }

    public function testHavingGroupsAreParenthesised(): void
    {
        $select = $this->select()
            ->groupBy('user_id')
            ->having(Expression::of('COUNT(*)'), '>', 5)
            ->orHavingOpen()
            ->having(Expression::of('SUM(total)'), '>', 100)
            ->andHaving('user_id', '<', 10)
            ->havingClose();

        $this->assertStringContainsString(
            'HAVING COUNT(*) > ? OR (SUM(total) > ? AND `user_id` < ?)',
            $select->toSql(),
        );
    }

    public function testAndHavingOpenAndTheCloseSpellingsReadTheSameAsTheirBaseForm(): void
    {
        $spelled = $this->select()
            ->groupBy('user_id')
            ->having(Expression::of('COUNT(*)'), '>', 5)
            ->andHavingOpen()
            ->having('user_id', '<', 10)
            ->andHavingClose();

        $plain = $this->select()
            ->groupBy('user_id')
            ->having(Expression::of('COUNT(*)'), '>', 5)
            ->havingOpen()
            ->having('user_id', '<', 10)
            ->havingClose();

        $this->assertSame($plain->toSql(), $spelled->toSql());
        $this->assertSame($plain->toSql(), $this->select()
            ->groupBy('user_id')
            ->having(Expression::of('COUNT(*)'), '>', 5)
            ->havingOpen()
            ->having('user_id', '<', 10)
            ->orHavingClose()
            ->toSql());
    }

    public function testHavingRawGoesInAsWrittenAndCarriesItsBindings(): void
    {
        $select = $this->select()
            ->groupBy('user_id')
            ->havingRaw('COUNT(*) BETWEEN ? AND ?', [1, 5]);

        $this->assertStringContainsString('HAVING COUNT(*) BETWEEN ? AND ?', $select->toSql());
        $this->assertSame([1, 5], $select->compile()->bindings);
    }

    public function testOrHavingRawJoinsWithOr(): void
    {
        $select = $this->select()
            ->groupBy('user_id')
            ->having(Expression::of('COUNT(*)'), '>', 5)
            ->orHavingRaw('SUM(total) > ?', [100]);

        $this->assertStringContainsString('HAVING COUNT(*) > ? OR SUM(total) > ?', $select->toSql());
        $this->assertSame([5, 100], $select->compile()->bindings);
    }

    public function testHavingBindingsFollowTheWhereBindings(): void
    {
        $select = $this->select()
            ->where('status', 'paid')
            ->groupBy('user_id')
            ->having(Expression::of('COUNT(*)'), '>', 5);

        $this->assertSame(['paid', 5], $select->compile()->bindings);
    }

    public function testHavingWithoutGroupByIsWritten(): void
    {
        $select = $this->select()->having(Expression::of('COUNT(*)'), '>', 5);

        $this->assertStringContainsString('HAVING COUNT(*) > ?', $select->toSql());
    }

    public function testAHavingGroupLeftOpenIsRefusedWhenTheStatementIsCompiled(): void
    {
        $select = $this->select()->groupBy('user_id')->havingOpen()->having('user_id', '<', 10);

        $thrown = $this->assertThrows(LogicException::class, static fn () => $select->toSql());

        $this->assertStringContainsString(
            'A group of HAVING conditions was opened and not closed; call havingClose() 1 more time.',
            $thrown->getMessage(),
        );
    }

    public function testTheCountOfUnclosedHavingGroupsIsNamed(): void
    {
        $select = $this->select()->groupBy('user_id')->havingOpen()->havingOpen();

        $thrown = $this->assertThrows(LogicException::class, static fn () => $select->toSql());

        $this->assertStringContainsString(
            'call havingClose() 2 more times.',
            $thrown->getMessage(),
        );
    }

    public function testClosingAHavingGroupThatWasNeverOpenedIsRefusedAtOnce(): void
    {
        $select = $this->select()->groupBy('user_id');

        $thrown = $this->assertThrows(LogicException::class, static fn () => $select->havingClose());

        $this->assertStringContainsString(
            'No group of HAVING conditions is open, so there is nothing to close.',
            $thrown->getMessage(),
        );
    }

    public function testACallbackCannotCloseAHavingGroupItDidNotOpen(): void
    {
        $select = $this->select()
            ->groupBy('user_id')
            ->havingOpen()
            ->having('user_id', 1);

        $thrown = $this->assertThrows(
            LogicException::class,
            static fn () => $select->when(true, static fn (Select $q) => $q->havingClose()),
        );

        $this->assertSame(
            'This group of HAVING conditions was opened outside the callback holding the builder,'
            . ' so the callback cannot close it.',
            $thrown->getMessage(),
        );
    }

    public function testACallbackMayOpenAndCloseAHavingGroupOfItsOwn(): void
    {
        $select = $this->select()
            ->groupBy('user_id')
            ->having('user_id', '>', 1)
            ->when(true, static fn (Select $q) => $q
                ->orHavingOpen()
                ->having('user_id', '<', 10)
                ->andHaving('user_id', '>', 5)
                ->havingClose());

        $this->assertStringContainsString(
            'HAVING `user_id` > ? OR (`user_id` < ? AND `user_id` > ?)',
            $select->toSql(),
        );
    }

    public function testAHavingGroupLeftOpenByACallbackIsReportedWhenTheStatementIsCompiled(): void
    {
        $select = $this->select()
            ->groupBy('user_id')
            ->when(true, static fn (Select $q) => $q->havingOpen()->having('user_id', 1));

        $thrown = $this->assertThrows(LogicException::class, static fn () => $select->toSql());

        $this->assertSame(
            'A callback opened a group of HAVING conditions and returned without closing it.'
            . ' Close it inside the callback.',
            $thrown->getMessage(),
        );
    }

    public function testAHavingGroupLeftOpenByACallbackIsClosedForItSoALaterCloseTakesNothing(): void
    {
        $select = $this->select()
            ->groupBy('user_id')
            ->when(true, static fn (Select $q) => $q->havingOpen()->having('user_id', 1));

        // The group the callback left open is closed for it, so the depth is
        // what it was before the callback ran and this close finds nothing.
        // Left open, it would take the callback's group and the conditions
        // written here would land inside its parentheses.
        $thrown = $this->assertThrows(LogicException::class, static fn () => $select->havingClose());

        $this->assertSame(
            'No group of HAVING conditions is open, so there is nothing to close.',
            $thrown->getMessage(),
        );
    }

    public function testTheHavingFloorIsPutBackWhenTheCallbackReturns(): void
    {
        $select = $this->select()
            ->groupBy('user_id')
            ->havingOpen()
            ->having('user_id', '>', 1)
            ->when(true, static fn (Select $q) => $q->andHaving('user_id', '<', 100))
            ->havingClose();

        $this->assertStringContainsString('HAVING (`user_id` > ? AND `user_id` < ?)', $select->toSql());
    }

    public function testHavingRefusesAColumnWithNothingToCompareAgainst(): void
    {
        $select = $this->select()->groupBy('user_id');

        $thrown = $this->assertThrows(
            InvalidArgumentException::class,
            static fn () => $select->having('user_id'),
        );

        $this->assertSame(
            'A comparison needs something to compare against, but only a column was given.'
            . ' Pass a value, or an operator and a value.',
            $thrown->getMessage(),
        );
    }

    public function testHavingRefusesAnOperatorThatIsNotAString(): void
    {
        $select = $this->select()->groupBy('user_id');

        $thrown = $this->assertThrows(
            InvalidArgumentException::class,
            static fn () => $select->having('user_id', 10, 20),
        );

        $this->assertSame('A comparison operator must be a string, got int.', $thrown->getMessage());
    }

    public function testAnEmptyHavingGroupWritesNoClause(): void
    {
        $select = $this->select()->groupBy('user_id')->havingOpen()->havingClose();

        $this->assertStringNotContainsString('HAVING', $select->toSql());
    }

    public function testAnEmptyHavingGroupDoesNotTakeTheConditionsAfterItWithIt(): void
    {
        $select = $this->select()
            ->havingOpen()
            ->havingClose()
            ->having('user_id', '>', 1);

        $this->assertSame('SELECT `user_id` FROM `orders` HAVING `user_id` > ?', $select->toSql());
    }

    public function testCountIsAllowedWhenTheOnlyHavingPartsAreAnEmptyGroup(): void
    {
        $select = $this->select()
            ->havingOpen()
            ->when(false, static fn (Select $q) => $q->having('user_id', 1))
            ->havingClose();

        $this->assertStringNotContainsString('HAVING', $select->toSql());
        $this->assertSame(3, $select->count());
    }

    public function testChunkByIdIsAllowedWhenTheOnlyHavingPartsAreAnEmptyGroup(): void
    {
        $this->select()
            ->havingOpen()
            ->havingClose()
            ->chunkById(2, function (Result $batch): bool {
                $this->batchSizes[] = \count($batch->asArray());

                // The walk ends on its own after two batches. The bound is here
                // so that a build in which the cursor stops narrowing the rows
                // fails on the assertion below instead of reading the same
                // batch forever.
                return \count($this->batchSizes) < 4;
            }, 'user_id');

        $this->assertSame([2, 1], $this->batchSizes);
    }

    public function testCountReadsAGroupedStatementAsATableAndCountsItsRows(): void
    {
        $handler = $this->attachLogger();

        $count = $this->connection->select('status')->from('orders')->groupBy('status')->count();

        $this->assertSame(2, $count);
        $this->assertSame(
            'SELECT COUNT(*) FROM (SELECT `status` FROM `orders` GROUP BY `status`) AS `sloop_groups`',
            $this->loggedSql($handler),
        );
    }

    public function testCountOfAGroupedStatementKeepsItsSortAndDropsItsRowWindow(): void
    {
        $handler = $this->attachLogger();

        $count = $this->connection->select('status')
            ->from('orders')
            ->groupBy('status')
            ->orderBy('status')
            ->limit(1)
            ->offset(1)
            ->count();

        $this->assertSame(2, $count);
        $this->assertSame(
            'SELECT COUNT(*) FROM (SELECT `status` FROM `orders` GROUP BY `status` ORDER BY `status` ASC)'
                . ' AS `sloop_groups`',
            $this->loggedSql($handler),
        );
    }

    public function testCountOfAGroupedStatementFailsWhereReadingItsRowsFails(): void
    {
        // The sort stays inside, so a sort the statement cannot carry stops the
        // count the way it stops execute() instead of being counted past.
        $select = $this->connection->select('status')->from('orders')->groupBy('status')->orderBy('missing');

        $read  = $this->assertThrows(DatabaseException::class, static fn () => $select->execute());
        $count = $this->assertThrows(DatabaseException::class, static fn () => $select->count());

        $this->assertSame($read->getMessage(), $count->getMessage());
    }

    public function testCountOfAStatementThatOnlyAggregatesIsTheOneRowItReturns(): void
    {
        $handler = $this->attachLogger();
        $select  = $this->connection->select(Expression::count())->from('orders')->where('status', 'paid');

        $this->assertSame(\count($select->get()), $select->count());
        $this->assertSame(1, $select->count());
        $this->assertSame(
            'SELECT COUNT(*) FROM (SELECT COUNT(*) FROM `orders` WHERE `status` = ?) AS `sloop_groups`',
            $this->loggedSql($handler),
        );
    }

    public function testCountOfAStatementThatOnlyAggregatesIsOneWhenNothingMatches(): void
    {
        $select = $this->connection->select(Expression::max('id'))->from('orders')->where('status', 'gone');

        $this->assertSame(1, $select->count());
    }

    public function testCountOfAnAggregateSelectedUnderANameIsOne(): void
    {
        $select = $this->connection->select([Expression::sum('id'), 'total'])->from('orders');

        $this->assertSame(1, $select->count());
    }

    /**
     * @return array<string, array{Expression}>
     */
    public static function rawColumnProvider(): array
    {
        return [
            'an aggregate'     => [Expression::of('MAX(`id`)')],
            'not an aggregate' => [Expression::of('`id` + 1')],
        ];
    }

    #[DataProvider('rawColumnProvider')]
    public function testCountOfAStatementSelectingAnExpressionCountsTheRowsItReturns(Expression $column): void
    {
        // What an expression does is not read, so the statement is counted as
        // it would run: an aggregate folds the rows into one, and anything else
        // leaves one per match.
        $select = $this->connection->select($column)->from('orders');

        $this->assertSame(\count($select->get()), $select->count());
    }

    public function testCountOfAStatementSelectingRawSqlCountsTheRowsItReturns(): void
    {
        $select = $this->connection->select()->from('orders')->selectRaw('MAX(`id`) AS m');

        $this->assertSame(1, $select->count());
    }

    public function testCountOfAStatementThatOnlyAggregatesKeepsItsSortInside(): void
    {
        $handler = $this->attachLogger();

        $this->connection->select(Expression::count())->from('orders')->orderBy('id')->limit(1)->count();

        $this->assertSame(
            'SELECT COUNT(*) FROM (SELECT COUNT(*) FROM `orders` ORDER BY `id` ASC) AS `sloop_groups`',
            $this->loggedSql($handler),
        );
    }

    public function testCountOfAStatementSelectingColumnsOrAWindowCallCountsTheRowsDirectly(): void
    {
        $handler = $this->attachLogger();

        $count = $this->connection
            ->select('id', ['status', 'state'], [Expression::rank()->over()->orderBy('id'), 'position'])
            ->from('orders')
            ->count();

        $this->assertSame(3, $count);
        $this->assertSame('SELECT COUNT(*) FROM `orders`', $this->loggedSql($handler));
    }

    public function testExistsOfAStatementThatOnlyAggregatesIsTrueWhenNothingMatches(): void
    {
        $handler = $this->attachLogger();
        $select  = $this->connection->select(Expression::count())->from('orders')->where('status', 'gone');

        $this->assertTrue($select->exists());
        $this->assertSame(
            'SELECT 1 FROM (SELECT COUNT(*) FROM `orders` WHERE `status` = ? LIMIT 1) AS `sloop_groups` LIMIT 1',
            $this->loggedSql($handler),
        );
        $this->assertFalse($select->doesntExist());
    }

    public function testExistsOfAStatementSelectingColumnsAsksWhetherARowMatches(): void
    {
        $handler = $this->attachLogger();

        $this->assertFalse($this->connection->select('id')->from('orders')->where('status', 'gone')->exists());
        $this->assertSame('SELECT 1 FROM `orders` WHERE `status` = ? LIMIT 1', $this->loggedSql($handler));
    }

    public function testExistsOfAGroupedStatementReadsItsFirstRowAsWritten(): void
    {
        // The select list stays, because HAVING and the sort may name what it
        // selects. The row window is dropped as for any other statement.
        $handler = $this->attachLogger();
        $select  = $this->connection->select('status', [Expression::count(), 'n'])
            ->from('orders')
            ->groupBy('status')
            ->limit(5)
            ->offset(10);

        $this->assertTrue($select->exists());
        $this->assertSame(
            'SELECT `status`, COUNT(*) AS `n` FROM `orders` GROUP BY `status` LIMIT 1',
            $this->loggedSql($handler),
        );
    }

    public function testExistsOfAGroupedStatementSortedByASelectedAliasReadsTheAlias(): void
    {
        $handler = $this->attachLogger();
        $select  = $this->connection->select('status', [Expression::count(), 'n'])
            ->from('orders')
            ->groupBy('status')
            ->orderBy('n');

        $this->assertTrue($select->exists());
        $this->assertSame(
            'SELECT `status`, COUNT(*) AS `n` FROM `orders` GROUP BY `status` ORDER BY `n` ASC LIMIT 1',
            $this->loggedSql($handler),
        );
    }

    public function testExistsOfAStatementWhoseHavingNamesASelectedAliasReadsTheAlias(): void
    {
        // Replacing the select list with a constant would leave HAVING naming
        // a column the statement no longer has, which SQLite and both servers
        // refuse while get() and count() run the statement.
        $match = $this->connection->select([Expression::count(), 'total'])->from('orders')->havingRaw('total > 1');
        $none  = $this->connection->select([Expression::count(), 'total'])->from('orders')->havingRaw('total > 5');

        $this->assertCount(1, $match->get());
        $this->assertTrue($match->exists());
        $this->assertSame([], $none->get());
        $this->assertFalse($none->exists());
        $this->assertTrue($none->doesntExist());
    }

    public function testExistsOfAGroupedStatementWhoseHavingNamesASelectedAliasReadsTheAlias(): void
    {
        $handler = $this->attachLogger();
        $select  = $this->connection->select('status', [Expression::count(), 'total'])
            ->from('orders')
            ->groupBy('status')
            ->havingRaw('total > 1');

        $this->assertTrue($select->exists());
        $this->assertSame(
            'SELECT `status`, COUNT(*) AS `total` FROM `orders` GROUP BY `status` HAVING total > 1 LIMIT 1',
            $this->loggedSql($handler),
        );
        $this->assertFalse($select->havingRaw('total > 5')->exists());
    }

    public function testTheOtherShortcutsReadAStatementThatOnlyAggregatesDirectly(): void
    {
        // Only count() and exists() read such a statement as a table; first()
        // keeps writing it as it is.
        $handler = $this->attachLogger();

        $row = $this->connection->select([Expression::max('id'), 'top'])->from('orders')->first();

        $this->assertSame(['top' => 3], $row);
        $this->assertSame('SELECT MAX(`id`) AS `top` FROM `orders` LIMIT 1', $this->loggedSql($handler));
    }

    public function testCountOfAGroupedStatementKeepsItsConditionsAndHavingInside(): void
    {
        $handler = $this->attachLogger();

        $count = $this->connection->select('user_id')
            ->from('orders')
            ->where('status', 'paid')
            ->groupBy('user_id')
            ->having('user_id', '>', 10)
            ->count();

        $this->assertSame(1, $count);
        $this->assertSame(
            'SELECT COUNT(*) FROM (SELECT `user_id` FROM `orders` WHERE `status` = ? GROUP BY `user_id`'
                . ' HAVING `user_id` > ?) AS `sloop_groups`',
            $this->loggedSql($handler),
        );
    }

    public function testAWithClauseIsWrittenOnceOutsideTheTableAGroupedStatementIsReadAs(): void
    {
        $handler = $this->attachLogger();

        $count = $this->connection->select('user_id')
            ->with('recent', $this->connection->select('user_id')->from('orders')->where('id', '>', 1))
            ->from('recent')
            ->groupBy('user_id')
            ->count();

        $this->assertSame(2, $count);
        $this->assertSame(
            'WITH `recent` AS (SELECT `user_id` FROM `orders` WHERE `id` > ?)'
                . ' SELECT COUNT(*) FROM (SELECT `user_id` FROM `recent` GROUP BY `user_id`) AS `sloop_groups`',
            $this->loggedSql($handler),
        );
    }

    public function testCountOfAStatementWithOnlyAHavingClauseCountsTheRowsItReturns(): void
    {
        $select = $this->connection->select(Expression::of('COUNT(*) AS n'))
            ->from('orders')
            ->havingRaw('COUNT(*) > 1');

        $this->assertSame(\count($select->get()), $select->count());
        $this->assertSame(1, $select->count());
    }

    public function testCountLeavesAGroupedBuilderAsItWas(): void
    {
        $select = $this->connection->select('status')->from('orders')->groupBy('status')->orderBy('status')->limit(1);

        $select->count();

        $this->assertSame(
            'SELECT `status` FROM `orders` GROUP BY `status` ORDER BY `status` ASC LIMIT 1',
            $select->toSql(),
        );
    }

    public function testPaginateCountsTheGroupsForItsTotal(): void
    {
        $page = $this->connection->select('status')
            ->from('orders')
            ->groupBy('status')
            ->orderBy('status')
            ->paginate(1, 2);

        $this->assertSame(2, $page->total);
        $this->assertSame([['status' => 'paid']], $page->items->asArray());
    }

    public function testChunkByIdWalksTheRowsAGroupedStatementReturns(): void
    {
        $handler = $this->attachLogger();

        $this->connection->select('status', Expression::of('COUNT(*) AS n'))
            ->from('orders')
            ->groupBy('status')
            ->chunkById(1, function (Result $batch): bool {
                $this->walked = [...$this->walked, ...$batch->asArray()];

                // Bounded for the reason the empty-group walk above gives.
                return \count($this->walked) < 4;
            }, 'status');

        $this->assertSame([['status' => 'open', 'n' => 1], ['status' => 'paid', 'n' => 2]], $this->walked);
        $this->assertSame(
            'SELECT * FROM (SELECT `status`, COUNT(*) AS n FROM `orders` GROUP BY `status`) AS `sloop_groups`'
                . ' WHERE `status` > ? ORDER BY `status` ASC LIMIT 1',
            $this->loggedSql($handler),
        );
    }

    public function testTheOtherShortcutsReadAGroupedStatementDirectly(): void
    {
        // Only the shortcuts that fold or walk the rows read a grouped
        // statement as a table. The others keep writing it as it is, so a
        // column named with its table still reaches the column it names.
        $handler = $this->attachLogger();
        $select  = $this->connection->select('orders.status')->from('orders')->groupBy('orders.status')->orderBy('orders.status');

        $this->assertSame(['open', 'paid'], $select->pluck('orders.status'));
        $this->assertSame(
            'SELECT `orders`.`status` FROM `orders` GROUP BY `orders`.`status` ORDER BY `orders`.`status` ASC',
            $this->loggedSql($handler),
        );
        $this->assertSame('open', $select->value('orders.status'));
        $this->assertTrue($select->exists());
        $this->assertSame([['status' => 'open']], $select->limit(1)->get());
    }

    public function testPluckKeysAGroupedStatementByAColumnNamedWithItsTable(): void
    {
        $plucked = $this->connection->select('orders.user_id', 'orders.status')
            ->from('orders')
            ->groupBy('orders.user_id', 'orders.status')
            ->pluck('orders.status', 'orders.user_id');

        $this->assertSame([10 => 'paid', 20 => 'paid', 30 => 'open'], $plucked);
    }

    public function testChunkByIdRefusesAColumnNamedWithItsTableOnAGroupedStatement(): void
    {
        $select = $this->connection->select('orders.status')->from('orders')->groupBy('orders.status');

        $thrown = $this->assertThrows(
            LogicException::class,
            static fn () => $select->chunkById(1, static fn (): bool => true, 'orders.status'),
        );

        $this->assertSame(
            'chunkById() reads a grouped statement as a table of its own, whose rows belong to no table, so'
                . ' "orders.status" cannot be found there. Name the column alone, or by the name given with'
                . ' [$column, $name].',
            $thrown->getMessage(),
        );
    }

    public function testGroupByComesAfterTheWhereClauseAndBeforeTheOrderBy(): void
    {
        $select = $this->select()
            ->where('status', 'paid')
            ->groupBy('user_id')
            ->having(Expression::of('COUNT(*)'), '>', 2)
            ->orderBy('user_id', 'DESC')
            ->limit(10);

        $this->assertSame(
            'SELECT `user_id` FROM `orders` WHERE `status` = ? GROUP BY `user_id`'
            . ' HAVING COUNT(*) > ? ORDER BY `user_id` DESC LIMIT 10',
            $select->toSql(),
        );
    }

    // A Delete test kept here on purpose: it is the only test that runs
    // BuilderWhere's own enterCallbackScope() / leaveCallbackScope(), the
    // ones Select overrides and Delete does not.
    // Infection runs the files that cover a mutated line, so making those
    // base methods private is killed by the HAVING floor tests above; moved
    // to DeleteTest, those two mutants survive.
    public function testACallbackHandedByWhenToADeleteWritesItsConditionsIntoTheWhereClause(): void
    {
        $delete = $this->connection->delete('orders')
            ->where('status', 'open')
            ->when(true, static fn (Delete $d): Delete => $d->where('id', '>', 2));

        $this->assertSame('DELETE FROM `orders` WHERE `status` = ? AND `id` > ?', $delete->toSql());
        $this->assertSame(['open', 2], $delete->toBindings());
    }
}
