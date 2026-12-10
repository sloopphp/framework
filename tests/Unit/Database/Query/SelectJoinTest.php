<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Database\Query;

use Closure;
use InvalidArgumentException;
use LogicException;
use PDO;
use Pdo\Sqlite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sloop\Database\Connection;
use Sloop\Database\Query\Expression;
use Sloop\Database\Query\Grammar;
use Sloop\Database\Query\Select;
use Sloop\Tests\Support\ThrowsAssertions;

final class SelectJoinTest extends TestCase
{
    use ThrowsAssertions;

    private Connection $connection;

    protected function setUp(): void
    {
        $sqlite = new Sqlite('sqlite::memory:', null, null, [
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $sqlite->createFunction('version', static fn (): string => '8.0.37');

        $this->connection = new Connection($sqlite, 'join_test');
    }

    private function select(): Select
    {
        return $this->connection->select('users.id', 'posts.title')->from('users');
    }

    public function testJoinWritesAnInnerJoinWithItsOnClause(): void
    {
        $select = $this->select()
            ->join('posts')
            ->on('posts.user_id', '=', 'users.id');

        $this->assertSame(
            'SELECT `users`.`id`, `posts`.`title` FROM `users` JOIN `posts` ON `posts`.`user_id` = `users`.`id`',
            $select->toSql(),
        );
    }

    public function testLeftJoinAndRightJoinWriteTheirOwnKeyword(): void
    {
        $left  = $this->select()->leftJoin('posts')->on('posts.user_id', '=', 'users.id');
        $right = $this->select()->rightJoin('posts')->on('posts.user_id', '=', 'users.id');

        $this->assertStringContainsString('LEFT JOIN `posts` ON', $left->toSql());
        $this->assertStringContainsString('RIGHT JOIN `posts` ON', $right->toSql());
    }

    public function testOnTakesTwoArgumentsAsAnEqualityComparison(): void
    {
        $select = $this->select()
            ->join('posts')
            ->on('posts.user_id', 'users.id');

        $this->assertStringContainsString('ON `posts`.`user_id` = `users`.`id`', $select->toSql());
    }

    public function testAndOnAndOrOnJoinTheConditionsTheyAdd(): void
    {
        $select = $this->select()
            ->join('posts')
            ->on('posts.user_id', '=', 'users.id')
            ->andOn('posts.published', '=', 'users.score')
            ->orOn('posts.id', '=', 'users.id');

        $this->assertStringContainsString(
            'ON `posts`.`user_id` = `users`.`id` AND `posts`.`published` = `users`.`score`'
            . ' OR `posts`.`id` = `users`.`id`',
            $select->toSql(),
        );
    }

    public function testOnGroupsAreParenthesised(): void
    {
        $select = $this->select()
            ->join('posts')
            ->on('posts.user_id', '=', 'users.id')
            ->orOnOpen()
            ->on('posts.published', '=', 'users.score')
            ->andOn('posts.id', '=', 'users.id')
            ->onClose();

        $this->assertStringContainsString(
            'ON `posts`.`user_id` = `users`.`id` OR (`posts`.`published` = `users`.`score`'
            . ' AND `posts`.`id` = `users`.`id`)',
            $select->toSql(),
        );
    }

    public function testAndOnOpenAndTheCloseSpellingsReadTheSameAsTheirBaseForm(): void
    {
        $select = $this->select()
            ->join('posts')
            ->on('posts.user_id', '=', 'users.id')
            ->andOnOpen()
            ->on('posts.published', '=', 'users.score')
            ->andOnClose()
            ->onOpen()
            ->on('posts.id', '=', 'users.id')
            ->orOnClose();

        $this->assertStringContainsString(
            'ON `posts`.`user_id` = `users`.`id` AND (`posts`.`published` = `users`.`score`)'
            . ' AND (`posts`.`id` = `users`.`id`)',
            $select->toSql(),
        );
    }

    public function testSeveralJoinsAreWrittenInTheOrderTheyWereAdded(): void
    {
        $select = $this->select()
            ->join('posts')
            ->on('posts.user_id', '=', 'users.id')
            ->leftJoin('comments')
            ->on('comments.post_id', '=', 'posts.id');

        $this->assertSame(
            'SELECT `users`.`id`, `posts`.`title` FROM `users`'
            . ' JOIN `posts` ON `posts`.`user_id` = `users`.`id`'
            . ' LEFT JOIN `comments` ON `comments`.`post_id` = `posts`.`id`',
            $select->toSql(),
        );
    }

    public function testANewJoinTakesTheConditionsAddedAfterIt(): void
    {
        $select = $this->select()
            ->join('posts')
            ->on('posts.user_id', '=', 'users.id')
            ->leftJoin('comments')
            ->on('comments.post_id', '=', 'posts.id')
            ->andOn('comments.user_id', '=', 'users.id');

        $this->assertStringContainsString(
            'JOIN `posts` ON `posts`.`user_id` = `users`.`id`'
            . ' LEFT JOIN `comments` ON `comments`.`post_id` = `posts`.`id`'
            . ' AND `comments`.`user_id` = `users`.`id`',
            $select->toSql(),
        );
    }

    public function testJoinsAreWrittenBetweenTheTableAndTheConditions(): void
    {
        $select = $this->select()
            ->join('posts')
            ->on('posts.user_id', '=', 'users.id')
            ->where('users.status', 'active');

        $this->assertSame(
            'SELECT `users`.`id`, `posts`.`title` FROM `users`'
            . ' JOIN `posts` ON `posts`.`user_id` = `users`.`id`'
            . ' WHERE `users`.`status` = ?',
            $select->toSql(),
        );
        $this->assertSame(['active'], $select->toBindings());
    }

    public function testAnExpressionStandsWhereEitherSideOfAnOnConditionDoes(): void
    {
        $select = $this->select()
            ->join('posts')
            ->on(Expression::of('LOWER(`posts`.`title`)'), '=', Expression::of('?', ['sloop']));

        $this->assertStringContainsString('ON LOWER(`posts`.`title`) = ?', $select->toSql());
        $this->assertSame(['sloop'], $select->toBindings());
    }

    public function testOnBindingsComeBeforeTheConditionsOfTheStatement(): void
    {
        $select = $this->select()
            ->join('posts')
            ->on('posts.user_id', '=', Expression::of('?', [7]))
            ->where('users.status', 'active');

        $this->assertSame([7, 'active'], $select->toBindings());
    }

    public function testOnWithoutAJoinIsRefused(): void
    {
        $select = $this->select();

        $exception = $this->assertThrows(LogicException::class, static fn () => $select->on('a.id', '=', 'b.id'));

        $this->assertSame(
            'An ON condition belongs to a join, so call join() before on().',
            $exception->getMessage(),
        );
    }

    public function testOnOpenWithoutAJoinIsRefused(): void
    {
        $select = $this->select();

        $this->assertThrows(LogicException::class, static fn () => $select->onOpen());
    }

    public function testAJoinWithoutAnOnConditionIsRefused(): void
    {
        $select = $this->select()->join('posts');

        $exception = $this->assertThrows(LogicException::class, static fn () => $select->toSql());

        $this->assertSame(
            'The join on `posts` carries no ON condition, so it would pair every row with every other.'
            . ' Add one with on(), or write the cross join as a raw statement.',
            $exception->getMessage(),
        );
    }

    public function testAGroupThatOnlyOpenedAndClosedLeavesTheJoinWithoutACondition(): void
    {
        $select = $this->select()->join('posts')->onOpen()->onClose();

        $this->assertThrows(LogicException::class, static fn () => $select->toSql());
    }

    public function testAnOnGroupLeftOpenIsRefusedWhenTheStatementIsCompiled(): void
    {
        $select = $this->select()
            ->join('posts')
            ->on('posts.user_id', '=', 'users.id')
            ->onOpen()
            ->on('posts.published', '=', 'users.score');

        $exception = $this->assertThrows(LogicException::class, static fn () => $select->toSql());

        $this->assertSame(
            'A group of ON conditions was opened and not closed; call onClose() 1 more time.',
            $exception->getMessage(),
        );
    }

    public function testAnOnGroupLeftOpenIsRefusedWhenTheNextJoinStarts(): void
    {
        $select = $this->select()
            ->join('posts')
            ->on('posts.user_id', '=', 'users.id')
            ->onOpen();

        $exception = $this->assertThrows(LogicException::class, static fn () => $select->leftJoin('comments'));

        $this->assertSame(
            'A group of ON conditions was opened and not closed; call onClose() 1 more time.',
            $exception->getMessage(),
        );
    }

    public function testTwoOnGroupsLeftOpenAreCountedInTheMessage(): void
    {
        $select = $this->select()
            ->join('posts')
            ->on('posts.user_id', '=', 'users.id')
            ->onOpen()
            ->onOpen();

        $exception = $this->assertThrows(LogicException::class, static fn () => $select->toSql());

        $this->assertSame(
            'A group of ON conditions was opened and not closed; call onClose() 2 more times.',
            $exception->getMessage(),
        );
    }

    public function testClosingAnOnGroupThatWasNeverOpenedIsRefused(): void
    {
        $select = $this->select()->join('posts')->on('posts.user_id', '=', 'users.id');

        $exception = $this->assertThrows(LogicException::class, static fn () => $select->onClose());

        $this->assertSame(
            'No group of ON conditions is open, so there is nothing to close.',
            $exception->getMessage(),
        );
    }

    public function testAnOperatorTestingAgainstAKeywordIsRefusedOnAJoin(): void
    {
        $select = $this->select()->join('posts');

        $exception = $this->assertThrows(
            InvalidArgumentException::class,
            static fn () => $select->on('posts.user_id', 'IS', 'users.id'),
        );

        $this->assertSame(
            'IS tests against a keyword, so it compares a column against NULL, TRUE or FALSE rather than'
            . ' against another column; it has no meaning in an ON clause.',
            $exception->getMessage(),
        );
    }

    public function testAnExpressionCannotStandWhereTheOperatorGoes(): void
    {
        $select = $this->select()->join('posts');

        $exception = $this->assertThrows(
            InvalidArgumentException::class,
            static fn () => $select->on('posts.user_id', Expression::of('='), 'users.id'),
        );

        $this->assertSame(
            'A comparison operator must be a string, got Sloop\\Database\\Query\\Expression.',
            $exception->getMessage(),
        );
    }

    public function testAnOnConditionWithoutARightHandSideIsRefused(): void
    {
        $select = $this->select()->join('posts');

        $exception = $this->assertThrows(
            InvalidArgumentException::class,
            static fn () => $select->on('posts.user_id', '=', null),
        );

        $this->assertSame(
            'An ON condition compares two columns, so the right-hand side cannot be null.'
            . ' Write a column, or an Expression carrying the value it stands for.',
            $exception->getMessage(),
        );
    }

    public function testAnUnsupportedOperatorIsRefusedOnAJoin(): void
    {
        $select = $this->select()->join('posts');

        $exception = $this->assertThrows(
            InvalidArgumentException::class,
            static fn () => $select->on('posts.user_id', '=>', 'users.id'),
        );

        $this->assertSame('Unsupported comparison operator "=>".', $exception->getMessage());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function joinComparisonOperatorProvider(): array
    {
        return [
            'equal'         => ['='],
            'not equal'     => ['!='],
            'less than'     => ['<'],
            'null safe'     => ['<=>'],
            'like'          => ['LIKE'],
            'lower cased'   => ['like'],
        ];
    }

    #[DataProvider('joinComparisonOperatorProvider')]
    public function testAnOperatorComparingTwoColumnsIsWrittenUpperCased(string $operator): void
    {
        $select = $this->select()
            ->join('posts')
            ->on('posts.user_id', $operator, 'users.id');

        $this->assertStringContainsString(
            'ON `posts`.`user_id` ' . strtoupper($operator) . ' `users`.`id`',
            $select->toSql(),
        );
    }

    public function testTheTablePrefixReachesBothTheJoinedTableAndItsColumns(): void
    {
        $this->connection->setGrammar(new Grammar('wp_'));

        $select = $this->connection->select('users.id')
            ->from('users')
            ->join('posts')
            ->on('posts.user_id', '=', 'users.id');

        $this->assertSame(
            'SELECT `wp_users`.`id` FROM `wp_users` JOIN `wp_posts` ON `wp_posts`.`user_id` = `wp_users`.`id`',
            $select->toSql(),
        );
    }

    public function testAJoinAliasIsWrittenAfterTheTableName(): void
    {
        $select = $this->connection->select('a.name', 'e.name')
            ->from('posts')
            ->join('users', 'a')->on('a.id', '=', 'posts.author_id')
            ->leftJoin('users', 'e')->on('e.id', '=', 'posts.editor_id');

        $this->assertSame(
            'SELECT `a`.`name`, `e`.`name` FROM `posts`'
            . ' JOIN `users` AS `a` ON `a`.`id` = `posts`.`author_id`'
            . ' LEFT JOIN `users` AS `e` ON `e`.`id` = `posts`.`editor_id`',
            $select->toSql(),
        );
    }

    public function testRightJoinTakesAnAliasAsWell(): void
    {
        $select = $this->select()->rightJoin('posts', 'p')->on('p.user_id', '=', 'users.id');

        $this->assertStringContainsString('RIGHT JOIN `posts` AS `p` ON `p`.`user_id` = `users`.`id`', $select->toSql());
    }

    public function testTheTablePrefixReachesAJoinAliasAndTheColumnsWrittenAgainstIt(): void
    {
        $this->connection->setGrammar(new Grammar('wp_'));

        $select = $this->connection->select('a.name')
            ->from('posts')
            ->join('users', 'a')
            ->on('a.id', '=', 'posts.author_id');

        $this->assertSame(
            'SELECT `wp_a`.`name` FROM `wp_posts` JOIN `wp_users` AS `wp_a` ON `wp_a`.`id` = `wp_posts`.`author_id`',
            $select->toSql(),
        );
    }

    public function testAQualifiedJoinAliasIsRefused(): void
    {
        $select = $this->select();

        $exception = $this->assertThrows(InvalidArgumentException::class, static fn () => $select->join('posts', 'db.p'));

        $this->assertSame('An alias is one name, so it cannot be qualified, got db.p.', $exception->getMessage());
    }

    public function testAnAliasStaysOnItsJoinWhenOnConditionsAreAdded(): void
    {
        $select = $this->select()
            ->join('posts', 'p')
            ->on('p.user_id', '=', 'users.id')
            ->andOn('p.id', '=', 'users.id');

        $this->assertStringContainsString(
            'JOIN `posts` AS `p` ON `p`.`user_id` = `users`.`id` AND `p`.`id` = `users`.`id`',
            $select->toSql(),
        );
    }

    /**
     * @return array<string, array{0: Closure(Select): Select, 1: string, 2: string}>
     */
    public static function joinsReusingAName(): array
    {
        return [
            'the same table twice, neither aliased' => [
                static fn (Select $s): Select => $s->join('posts')->on('posts.user_id', '=', 'users.id')
                    ->join('posts')->on('posts.id', '=', 'users.id'),
                'posts',
                'posts',
            ],
            'two joins under one alias' => [
                static fn (Select $s): Select => $s->join('posts', 'p')->on('p.user_id', '=', 'users.id')
                    ->join('comments', 'p')->on('p.id', '=', 'users.id'),
                'comments',
                'p',
            ],
            'an alias naming the table read from' => [
                static fn (Select $s): Select => $s->join('posts', 'users')->on('users.id', '=', 'users.id'),
                'posts',
                'users',
            ],
            'a table named like an earlier alias' => [
                static fn (Select $s): Select => $s->join('comments', 'posts')->on('posts.id', '=', 'users.id')
                    ->join('posts')->on('posts.user_id', '=', 'users.id'),
                'posts',
                'posts',
            ],
        ];
    }

    /**
     * @param Closure(Select): Select $build
     */
    #[DataProvider('joinsReusingAName')]
    public function testAJoinReusingANameIsRefusedWhenTheStatementIsCompiled(Closure $build, string $table, string $name): void
    {
        $select = $build($this->select());

        $exception = $this->assertThrows(LogicException::class, static fn () => $select->toSql());

        $this->assertSame(
            'The join on `' . $table . '` goes by the name `' . $name . '`, which a table of the same schema in'
            . ' the statement already goes by, and both servers refuse two tables under one name. Join it under'
            . ' an alias the statement does not use yet.',
            $exception->getMessage(),
        );
    }

    public function testAJoinReusingTheAliasOfTheTableReadFromIsRefused(): void
    {
        $select = $this->connection->select('u.id')
            ->from('users', 'u')
            ->join('posts', 'u')
            ->on('u.id', '=', 'u.id');

        $this->assertThrows(LogicException::class, static fn () => $select->toSql());
    }

    public function testTheTableReadFromMayBeJoinedAgainUnderAnAlias(): void
    {
        $select = $this->connection->select('users.id', 'boss.id')
            ->from('users')
            ->join('users', 'boss')
            ->on('boss.id', '=', 'users.boss_id');

        $this->assertSame(
            'SELECT `users`.`id`, `boss`.`id` FROM `users` JOIN `users` AS `boss` ON `boss`.`id` = `users`.`boss_id`',
            $select->toSql(),
        );
    }

    public function testNamesDifferingOnlyInCaseAreLeftToTheServer(): void
    {
        $select = $this->select()
            ->join('posts', 'p')->on('p.user_id', '=', 'users.id')
            ->join('posts', 'P')->on('P.id', '=', 'users.id');

        $this->assertStringContainsString('JOIN `posts` AS `P` ON', $select->toSql());
    }

    public function testAnAliasNamingTheTableReadFromInTheSameWrittenSchemaIsRefused(): void
    {
        $select = $this->connection->select('t.id')
            ->from('archive.t')
            ->join('archive.u', 't')
            ->on('t.id', '=', 't.id');

        $exception = $this->assertThrows(LogicException::class, static fn () => $select->toSql());

        $this->assertStringStartsWith('The join on `archive.u` goes by the name `t`,', $exception->getMessage());
    }

    public function testJoinsAfterACommonTableExpressionAreStillChecked(): void
    {
        $select = $this->connection->select('users.id')
            ->with('c', $this->connection->select('id')->from('users'))
            ->from('users')
            ->join('c')->on('c.id', '=', 'users.id')
            ->join('posts')->on('posts.user_id', '=', 'users.id')
            ->join('posts')->on('posts.id', '=', 'users.id');

        $this->assertThrows(LogicException::class, static fn () => $select->toSql());
    }

    public function testOneAliasOnTablesOfTheSameWrittenSchemaIsRefused(): void
    {
        $select = $this->connection->select('x.id')
            ->from('archive.t', 'x')
            ->join('archive.u', 'x')
            ->on('x.id', '=', 'x.id');

        $this->assertThrows(LogicException::class, static fn () => $select->toSql());
    }

    /**
     * @return array<string, array{0: Closure(Connection): Select}>
     */
    public static function namesTheServersDoNotRefuseAlike(): array
    {
        return [
            'one alias on tables of two schemas' => [
                static fn (Connection $c): Select => $c->select('x.id')->from('archive.t', 'x')
                    ->join('backup.u', 'x')->on('x.id', '=', 'x.id'),
            ],
            'a schema written on one side only' => [
                static fn (Connection $c): Select => $c->select('x.id')->from('archive.t', 'x')
                    ->join('u', 'x')->on('x.id', '=', 'x.id'),
            ],
            'a statement read as a table and a join under its alias' => [
                static fn (Connection $c): Select => $c->select('x.id')
                    ->from($c->select('id')->from('users'), 'x')
                    ->join('posts', 'x')->on('x.id', '=', 'x.id'),
            ],
            'a common table expression and a join under its name' => [
                static fn (Connection $c): Select => $c->select('x.id')
                    ->with('x', $c->select('id')->from('users'))
                    ->from('x')
                    ->join('posts', 'x')->on('x.id', '=', 'x.id'),
            ],
            'a common table expression joined to itself' => [
                static fn (Connection $c): Select => $c->select('x.id')
                    ->with('x', $c->select('id')->from('users'))
                    ->from('x')
                    ->join('x')->on('x.id', '=', 'x.id'),
            ],
        ];
    }

    /**
     * @param Closure(Connection): Select $build
     */
    #[DataProvider('namesTheServersDoNotRefuseAlike')]
    public function testANameNotCertainToCollideIsLeftToTheServer(Closure $build): void
    {
        $select = $build($this->connection);

        $this->assertStringContainsString(' ON `x`.`id` = `x`.`id`', $select->toSql());
    }
}
