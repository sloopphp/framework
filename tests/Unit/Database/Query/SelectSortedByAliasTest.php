<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Database\Query;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PDO;
use Pdo\Sqlite;
use PHPUnit\Framework\TestCase;
use Sloop\Database\Connection;
use Sloop\Database\LoggingOptions;
use Sloop\Database\Query\Expression;
use Sloop\Database\Query\Select;

// The servers are what settle whether each statement runs, and the Integration
// test of the same name holds count() and exists() to get() there. What these
// pin is which statement each shortcut writes: SQLite reads an alias in ORDER
// BY as both servers do.
final class SelectSortedByAliasTest extends TestCase
{
    private Connection $connection;

    private TestHandler $handler;

    protected function setUp(): void
    {
        $sqlite = new Sqlite('sqlite::memory:', null, null, [
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $sqlite->createFunction('version', static fn (): string => '8.0.37');
        $sqlite->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, score INTEGER NOT NULL)');
        $sqlite->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, title TEXT NOT NULL)');
        $sqlite->exec("INSERT INTO users (id, name, score) VALUES (1, 'alice', 30), (2, 'bob', 10), (3, 'carol', 20)");
        $sqlite->exec("INSERT INTO posts (id, user_id, title) VALUES (1, 1, 'a1'), (2, 1, 'a2'), (3, 2, 'b1'), (4, 2, 'b2')");

        $this->connection = new Connection($sqlite, 'sorted_by_alias_test');
        $this->handler    = new TestHandler();
        $this->connection->setLogger(new Logger('database', [$this->handler]), new LoggingOptions(logAllQueries: true));
    }

    private function loggedSql(): string
    {
        $records = $this->handler->getRecords();
        $this->assertNotSame([], $records, 'the connection logged no query');

        $last = end($records);
        $this->assertNotFalse($last);

        $sql = $last->context['sql'] ?? null;
        $this->assertIsString($sql);

        return $sql;
    }

    /**
     * @return list<string>
     */
    private function loggedSqls(): array
    {
        $sqls = [];

        foreach ($this->handler->getRecords() as $record) {
            $sql = $record->context['sql'] ?? null;
            $this->assertIsString($sql);
            $sqls[] = $sql;
        }

        return $sqls;
    }

    private function compiledCount(Select $select): string
    {
        // SQLite refuses neither shape, so running it says which one was written.
        $select->count();

        return $this->loggedSql();
    }

    public function testCountSortedByAColumnAliasSortsByTheColumnItNames(): void
    {
        $select = $this->connection->select('id', ['score', 'k'])->from('users')->orderBy('k', 'DESC');

        $this->assertSame(3, $select->count());
        $this->assertSame('SELECT COUNT(*) FROM `users` ORDER BY `score` DESC', $this->loggedSql());
    }

    public function testCountKeepsTheSortTermsThatNameNoAlias(): void
    {
        $select = $this->connection->select('id', ['score', 'k'])->from('users')->orderBy('k')->orderBy('id');

        $this->assertSame(3, $select->count());
        $this->assertSame('SELECT COUNT(*) FROM `users` ORDER BY `score` ASC, `id` ASC', $this->loggedSql());
    }

    public function testCountMatchesASortTermToAnAliasWhateverTheCase(): void
    {
        $select = $this->connection->select('id', ['score', 'k'])->from('users')->orderBy('K');

        $this->assertSame(3, $select->count());
        $this->assertSame('SELECT COUNT(*) FROM `users` ORDER BY `score` ASC', $this->loggedSql());
    }

    public function testCountSortedByAQualifiedColumnAliasSortsByTheQualifiedColumn(): void
    {
        $select = $this->connection->select(['users.id', 'id'], 'posts.title')
            ->from('users')
            ->join('posts')
            ->on('posts.user_id', 'users.id')
            ->orderBy('id');

        $this->assertSame(4, $select->count());
        $this->assertSame(
            'SELECT COUNT(*) FROM `users` JOIN `posts` ON `posts`.`user_id` = `users`.`id` ORDER BY `users`.`id` ASC',
            $this->loggedSql(),
        );
    }

    public function testCountSortsByTheColumnBesideAWindowCallSelectedWithoutAName(): void
    {
        $select = $this->connection
            ->select(['score', 'k'], Expression::rowNumber()->over()->orderBy('score'))
            ->from('users')
            ->orderBy('k');

        $this->assertSame(3, $select->count());
        $this->assertSame('SELECT COUNT(*) FROM `users` ORDER BY `score` ASC', $this->loggedSql());
    }

    public function testCountLooksPastAWindowCallSelectedWithoutANameForARepeatedAlias(): void
    {
        $select = $this->connection
            ->select(Expression::rowNumber()->over()->orderBy('score'), ['score', 'k'], ['name', 'k'])
            ->from('users')
            ->orderBy('k');

        $this->assertStringContainsString('COUNT(*) OVER () AS `sloop_count`', $this->compiledCount($select));
    }

    public function testCountMatchesAnAliasOutsideAsciiWhateverTheCase(): void
    {
        $select = $this->connection->select('id', ['score', 'Ä'])->from('users')->orderBy('ä');

        $this->assertSame(3, $select->count());
        $this->assertSame('SELECT COUNT(*) FROM `users` ORDER BY `score` ASC', $this->loggedSql());
    }

    public function testCountDropsTheRowWindowWhenItSortsByTheColumn(): void
    {
        $select = $this->connection->select('id', ['score', 'k'])->from('users')->orderBy('k')->limit(1)->offset(1);

        $this->assertSame(3, $select->count());
        $this->assertSame('SELECT COUNT(*) FROM `users` ORDER BY `score` ASC', $this->loggedSql());
    }

    public function testCountSortedByAWindowAliasReadsTheCountBesideTheRows(): void
    {
        $select = $this->connection
            ->select('id', [Expression::rowNumber()->over()->orderBy('score'), 'k'])
            ->from('users')
            ->orderBy('k');

        $this->assertSame(3, $select->count());
        $this->assertSame(
            'SELECT `id`, ROW_NUMBER() OVER (ORDER BY `score` ASC) AS `k`, COUNT(*) OVER () AS `sloop_count`'
                . ' FROM `users` ORDER BY `k` ASC LIMIT 1',
            $this->loggedSql(),
        );
    }

    public function testCountSortedByAStatementAliasReadsTheCountBesideTheRows(): void
    {
        $posts = $this->connection->select(Expression::count())
            ->from('posts')
            ->where('posts.user_id', Expression::of('users.id'));

        $select = $this->connection->select('id', [$posts, 'k'])->from('users')->orderBy('k');

        $this->assertSame(3, $select->count());
        $this->assertSame(
            'SELECT `id`, (SELECT COUNT(*) FROM `posts` WHERE `posts`.`user_id` = users.id) AS `k`,'
                . ' COUNT(*) OVER () AS `sloop_count` FROM `users` ORDER BY `k` ASC LIMIT 1',
            $this->loggedSql(),
        );
    }

    public function testCountSortedByAnExpressionReadsTheCountBesideTheRows(): void
    {
        $select = $this->connection->select('id', ['score', 'k'])->from('users')->orderByRaw('k + 0');

        $this->assertSame(3, $select->count());
        $this->assertSame(
            'SELECT `id`, `score` AS `k`, COUNT(*) OVER () AS `sloop_count` FROM `users` ORDER BY k + 0 LIMIT 1',
            $this->loggedSql(),
        );
    }

    public function testCountSortedByAWindowCallReadsTheCountBesideTheRows(): void
    {
        $select = $this->connection->select('id', ['score', 'k'])->from('users')->orderBy(
            Expression::rowNumber()->over()->orderBy('score'),
        );

        $this->assertSame(3, $select->count());
        $this->assertSame(
            'SELECT `id`, `score` AS `k`, COUNT(*) OVER () AS `sloop_count` FROM `users`'
                . ' ORDER BY ROW_NUMBER() OVER (ORDER BY `score` ASC) ASC LIMIT 1',
            $this->loggedSql(),
        );
    }

    public function testCountWithAColumnAliasRepeatingAnotherNameReadsTheCountBesideTheRows(): void
    {
        // Whether `name` means the alias or the column is the server's to say,
        // so the sort is left as written for it to judge.
        $select = $this->connection->select('id', 'name', ['score', 'NAME'])
            ->from('users')
            ->orderBy('id')
            ->orderBy('name');

        $this->assertSame(
            'SELECT `id`, `name`, `score` AS `NAME`, COUNT(*) OVER () AS `sloop_count` FROM `users`'
                . ' ORDER BY `id` ASC, `name` ASC LIMIT 1',
            $this->compiledCount($select),
        );
    }

    public function testCountWithTheSameAliasTwiceReadsTheCountBesideTheRows(): void
    {
        $select = $this->connection->select(['score', 'k'], ['name', 'k'])->from('users')->orderBy('k');

        $this->assertSame(
            'SELECT `score` AS `k`, `name` AS `k`, COUNT(*) OVER () AS `sloop_count` FROM `users`'
                . ' ORDER BY `k` ASC LIMIT 1',
            $this->compiledCount($select),
        );
    }

    public function testCountWithEveryColumnSelectedReadsTheCountBesideTheRows(): void
    {
        $select = $this->connection->select('*', ['score', 'k'])->from('users')->orderBy('k');

        $this->assertSame(3, $select->count());
        $this->assertSame(
            'SELECT *, `score` AS `k`, COUNT(*) OVER () AS `sloop_count` FROM `users` ORDER BY `k` ASC LIMIT 1',
            $this->loggedSql(),
        );
    }

    public function testCountWithEveryColumnOfATableSelectedReadsTheCountBesideTheRows(): void
    {
        $select = $this->connection->select('users.*', ['score', 'k'])->from('users')->orderBy('k');

        $this->assertSame(3, $select->count());
        $this->assertSame(
            'SELECT `users`.*, `score` AS `k`, COUNT(*) OVER () AS `sloop_count` FROM `users`'
                . ' ORDER BY `k` ASC LIMIT 1',
            $this->loggedSql(),
        );
    }

    public function testCountBesideTheRowsDropsTheRowWindow(): void
    {
        $select = $this->connection
            ->select('id', [Expression::rowNumber()->over()->orderBy('score'), 'k'])
            ->from('users')
            ->orderBy('k')
            ->limit(1)
            ->offset(2);

        $this->assertSame(3, $select->count());
        $this->assertStringEndsWith('ORDER BY `k` ASC LIMIT 1', $this->loggedSql());
    }

    public function testCountBesideTheRowsIsZeroWhenNothingMatches(): void
    {
        $select = $this->connection
            ->select('id', [Expression::rowNumber()->over()->orderBy('score'), 'k'])
            ->from('users')
            ->where('id', 0)
            ->orderBy('k');

        $this->assertSame(0, $select->count());
    }

    public function testCountBesideTheRowsReadsItsOwnColumnWhenACallerColumnTakesItsName(): void
    {
        // Two columns under one name come back as the rightmost one, which is
        // the count: reading the first value of the row would read the score.
        $select = $this->connection
            ->select(['score', 'sloop_count'], [Expression::rowNumber()->over()->orderBy('score'), 'k'])
            ->from('users')
            ->orderBy('k');

        $this->assertSame(3, $select->count());
    }

    public function testCountSortedByATableColumnNamedLikeAnAliasCountsDirectly(): void
    {
        // A name with its table in front is the table's column, not the alias.
        $select = $this->connection
            ->select([Expression::rowNumber()->over()->orderBy('score'), 'id'])
            ->from('users')
            ->orderBy('users.id');

        $this->assertSame(3, $select->count());
        $this->assertSame('SELECT COUNT(*) FROM `users` ORDER BY `users`.`id` ASC', $this->loggedSql());
    }

    public function testCountSortedByAnExpressionWithNoAliasSelectedCountsDirectly(): void
    {
        $select = $this->connection->select('id', 'score')->from('users')->orderByRaw('score + 0');

        $this->assertSame(3, $select->count());
        $this->assertSame('SELECT COUNT(*) FROM `users` ORDER BY score + 0', $this->loggedSql());
    }

    public function testCountWithAnAliasNotSortedByCountsDirectly(): void
    {
        $select = $this->connection->select('id', ['score', 'k'])->from('users')->orderBy('id');

        $this->assertSame(3, $select->count());
        $this->assertSame('SELECT COUNT(*) FROM `users` ORDER BY `id` ASC', $this->loggedSql());
    }

    public function testCountOfAStatementThatMayFoldItsRowsIsStillReadAsATable(): void
    {
        $select = $this->connection->select([Expression::max('score'), 'k'])->from('users')->orderBy('k');

        $this->assertSame(1, $select->count());
        $this->assertSame(
            'SELECT COUNT(*) FROM (SELECT MAX(`score`) AS `k` FROM `users` ORDER BY `k` ASC) AS `sloop_groups`',
            $this->loggedSql(),
        );
    }

    public function testCountOfAGroupedStatementSortedByAnAliasIsStillReadAsATable(): void
    {
        $select = $this->connection->select(['name', 'k'])->from('users')->groupBy('name')->orderBy('k');

        $this->assertSame(3, $select->count());
        $this->assertSame(
            'SELECT COUNT(*) FROM (SELECT `name` AS `k` FROM `users` GROUP BY `name` ORDER BY `k` ASC) AS `sloop_groups`',
            $this->loggedSql(),
        );
    }

    public function testCountLeavesTheBuilderSortedAsItWas(): void
    {
        $select = $this->connection->select('id', ['score', 'k'])->from('users')->orderBy('k');

        $select->count();

        $this->assertSame('SELECT `id`, `score` AS `k` FROM `users` ORDER BY `k` ASC', $select->toSql());
    }

    public function testExistsSortedByAnAliasReadsTheStatementAsWritten(): void
    {
        $select = $this->connection->select('id', ['score', 'k'])->from('users')->orderBy('k')->limit(1)->offset(5);

        $this->assertTrue($select->exists());
        $this->assertSame('SELECT `id`, `score` AS `k` FROM `users` ORDER BY `k` ASC LIMIT 1', $this->loggedSql());
    }

    public function testExistsSortedByAnExpressionWithAnAliasSelectedReadsTheStatementAsWritten(): void
    {
        $select = $this->connection->select('id', ['score', 'k'])->from('users')->where('id', 0)->orderByRaw('k + 0');

        $this->assertFalse($select->exists());
        $this->assertSame(
            'SELECT `id`, `score` AS `k` FROM `users` WHERE `id` = ? ORDER BY k + 0 LIMIT 1',
            $this->loggedSql(),
        );
        $this->assertTrue($select->doesntExist());
    }

    public function testAggregateSortedByAColumnAliasSortsByTheColumnItNames(): void
    {
        $select = $this->connection->select('id', ['score', 'k'])->from('users')->orderBy('k', 'DESC');

        $this->assertSame(60, $select->sum('score'));
        $this->assertSame(['SELECT SUM(`score`) FROM `users` ORDER BY `score` DESC'], $this->loggedSqls());
    }

    public function testAggregateSortedByAWindowAliasReadsTheCallAsAWindowBesideTheRows(): void
    {
        $select = $this->connection
            ->select('id', [Expression::rowNumber()->over()->orderBy('score'), 'k'])
            ->from('users')
            ->orderBy('k');

        $this->assertSame(10, $select->min('score'));
        $this->assertSame(
            [
                'SELECT `id`, ROW_NUMBER() OVER (ORDER BY `score` ASC) AS `k`, MIN(`score`) OVER () AS `sloop_aggregate`'
                    . ' FROM `users` ORDER BY `k` ASC LIMIT 1',
            ],
            $this->loggedSqls(),
        );
    }

    public function testAggregateSortedByAWindowAliasReadsNullWhenNothingMatches(): void
    {
        $select = $this->connection
            ->select('id', [Expression::rowNumber()->over()->orderBy('score'), 'k'])
            ->from('users')
            ->where('id', 0)
            ->orderBy('k');

        $this->assertNull($select->max('score'));
    }

    public function testAggregateOfAFoldingStatementSortedByItsNameChecksTheStatementThenFoldsTheMatchedRows(): void
    {
        $select = $this->connection->select([Expression::count(), 'k'])->from('users')->where('id', '>', 1)->orderBy('k');

        $this->assertSame(30, $select->sum('score'));
        $this->assertSame(
            [
                'SELECT COUNT(*) AS `k` FROM `users` WHERE `id` > ? ORDER BY `k` ASC LIMIT 0',
                'SELECT SUM(`score`) FROM `users` WHERE `id` > ?',
            ],
            $this->loggedSqls(),
        );
    }

    public function testAggregateOfAnExpressionSortedByAWindowAliasChecksTheStatementThenFoldsTheMatchedRows(): void
    {
        $select = $this->connection
            ->select('id', [Expression::rowNumber()->over()->orderBy('score'), 'k'])
            ->from('users')
            ->where('id', '>', 1)
            ->orderBy('k');

        $this->assertSame(90, $select->sum(Expression::of('score * ?', [3])));
        $this->assertSame(
            [
                'SELECT `id`, ROW_NUMBER() OVER (ORDER BY `score` ASC) AS `k` FROM `users` WHERE `id` > ? ORDER BY `k` ASC LIMIT 0',
                'SELECT SUM(score * ?) FROM `users` WHERE `id` > ?',
            ],
            $this->loggedSqls(),
        );
    }

    public function testAddedColumnsTakeANameTheSelectListDoesNotGive(): void
    {
        $select = $this->connection
            ->select('id', ['score', 'SLOOP_VALUE'], ['name', 'sloop_value_2'], ['id', 'sloop_key'], [Expression::rowNumber()->over()->orderBy('score'), 'k'])
            ->from('users')
            ->orderBy('k');

        $select->pluck('id', 'name');

        $this->assertStringContainsString('`name` AS `sloop_key_2`, `id` AS `sloop_value_3`', $this->loggedSqls()[0]);
    }

    public function testAddedColumnsTakeANameATableColumnOfTheSelectListDoesNotGive(): void
    {
        $this->connection->statement('CREATE TABLE things (id INTEGER PRIMARY KEY, sloop_value TEXT NOT NULL, score INTEGER NOT NULL)');
        $this->connection->statement("INSERT INTO things (id, sloop_value, score) VALUES (1, 'x', 20), (2, 'y', 10)");
        $this->handler->clear();

        $select = $this->connection
            ->select('id', 'things.sloop_value', Expression::rowNumber()->over()->orderBy('score'), [Expression::rowNumber()->over()->orderBy('score'), 'k'])
            ->from('things')
            ->orderBy('k');

        $this->assertSame([2, 1], $select->pluck('id'));
        $this->assertStringContainsString('`id` AS `sloop_value_2`', $this->loggedSqls()[0]);
    }

    public function testShortcutsLeaveTheBuildersSortAsWritten(): void
    {
        $aliased = $this->connection->select('id', ['score', 'k'])->from('users')->orderBy('k');
        $aliased->value('id');
        $aliased->sum('score');
        $aliased->get();

        $folding = $this->connection->select([Expression::count(), 'k'])->from('users')->orderBy('k');
        $folding->sum('score');
        $folding->get();

        $sqls = $this->loggedSqls();

        $this->assertSame('SELECT `id`, `score` AS `k` FROM `users` ORDER BY `k` ASC', $sqls[2]);
        $this->assertSame('SELECT COUNT(*) AS `k` FROM `users` ORDER BY `k` ASC', $sqls[5]);
    }

    public function testAggregateOfAFoldingStatementSortedByAColumnReadsAsBefore(): void
    {
        $select = $this->connection->select([Expression::count(), 'k'])->from('users')->orderBy('id');

        $this->assertSame(60, $select->sum('score'));
        $this->assertSame(['SELECT SUM(`score`) FROM `users` ORDER BY `id` ASC'], $this->loggedSqls());
    }

    public function testValueAndPluckSortedByAColumnAliasSortByTheColumnItNames(): void
    {
        $select = $this->connection->select('id', ['score', 'k'])->from('users')->orderBy('k');

        $this->assertSame(2, $select->value('id'));
        $this->assertSame([2, 3, 1], $select->pluck('id'));
        $this->assertSame(
            [
                'SELECT `id` FROM `users` ORDER BY `score` ASC LIMIT 1',
                'SELECT `id` FROM `users` ORDER BY `score` ASC',
            ],
            $this->loggedSqls(),
        );
    }

    public function testValueAndPluckSortedByAWindowAliasReadTheColumnsBesideTheRows(): void
    {
        $select = $this->connection
            ->select('id', [Expression::rowNumber()->over()->orderBy('score'), 'k'])
            ->from('users')
            ->orderBy('k')
            ->limit(2)
            ->offset(1);

        $this->assertSame('carol', $select->value('name'));
        $this->assertSame(['carol' => 3, 'alice' => 1], $select->pluck('id', 'name'));
        $this->assertSame(
            [
                'SELECT `id`, ROW_NUMBER() OVER (ORDER BY `score` ASC) AS `k`, `name` AS `sloop_value`'
                    . ' FROM `users` ORDER BY `k` ASC LIMIT 1 OFFSET 1',
                'SELECT `id`, ROW_NUMBER() OVER (ORDER BY `score` ASC) AS `k`, `name` AS `sloop_key`, `id` AS `sloop_value`'
                    . ' FROM `users` ORDER BY `k` ASC LIMIT 2 OFFSET 1',
            ],
            $this->loggedSqls(),
        );
    }

    public function testPluckSortedByAWindowAliasListsTheColumnBesideTheRows(): void
    {
        $select = $this->connection
            ->select('id', [Expression::rowNumber()->over()->orderBy('score'), 'k'])
            ->from('users')
            ->orderBy('k');

        $this->assertSame(['bob', 'carol', 'alice'], $select->pluck('name'));
        $this->assertSame(
            [
                'SELECT `id`, ROW_NUMBER() OVER (ORDER BY `score` ASC) AS `k`, `name` AS `sloop_value`'
                    . ' FROM `users` ORDER BY `k` ASC',
            ],
            $this->loggedSqls(),
        );
    }

    public function testValueOfAFoldingStatementSortedByItsNameReadsTheColumnBesideTheRow(): void
    {
        $select = $this->connection->select([Expression::count(), 'k'])->from('users')->orderBy('k');

        $select->value('id');

        $this->assertSame(
            ['SELECT COUNT(*) AS `k`, `id` AS `sloop_value` FROM `users` ORDER BY `k` ASC LIMIT 1'],
            $this->loggedSqls(),
        );
    }

    public function testExistsWithAnAliasNotSortedByAsksForAConstantRow(): void
    {
        $select = $this->connection->select('id', ['score', 'k'])->from('users')->orderBy('id');

        $this->assertTrue($select->exists());
        $this->assertSame('SELECT 1 FROM `users` ORDER BY `id` ASC LIMIT 1', $this->loggedSql());
    }
}
