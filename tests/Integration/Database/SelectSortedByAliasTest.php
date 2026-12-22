<?php

declare(strict_types=1);

namespace Sloop\Tests\Integration\Database;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use Sloop\Database\Connection;
use Sloop\Database\Exception\QueryException;
use Sloop\Database\Query\Expression;
use Sloop\Database\Query\Select;
use Sloop\Tests\Support\ThrowsAssertions;
use Sloop\Tests\Support\TransactionalIntegrationTestCase;

// count() and exists() of a statement sorted by a name its select list gives
// are held to get() here: the same number of rows, and the same refusal where
// the server finds the name ambiguous. The unit test of the same name pins
// which statement each of them writes.
final class SelectSortedByAliasTest extends TransactionalIntegrationTestCase
{
    use ThrowsAssertions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection->statement(
            'INSERT INTO users (id, name, email, status, score, created_at) VALUES'
                . ' (1, ?, ?, ?, 30, NOW()), (2, ?, ?, ?, 10, NOW()), (3, ?, ?, ?, 20, NOW())',
            [
                'alice', 'alice@example.com', 'active',
                'bob', 'bob@example.com', 'active',
                'carol', 'carol@example.com', 'blocked',
            ],
        );
        $this->connection->statement(
            'INSERT INTO posts (id, user_id, title, published, created_at) VALUES'
                . ' (1, 1, ?, 1, NOW()), (2, 1, ?, 1, NOW()), (3, 2, ?, 0, NOW()), (4, 2, ?, 1, NOW())',
            ['a1', 'a2', 'b1', 'b2'],
        );
    }

    /**
     * @return array<string, array{Closure(Connection): Select, int}>
     */
    public static function sortedStatementProvider(): array
    {
        return [
            'a column alias' => [
                static fn (Connection $connection): Select => $connection->select('id', ['score', 'k'])->from('users')->orderBy('k'),
                3,
            ],
            'a window alias' => [
                static fn (Connection $connection): Select => $connection
                    ->select('id', [Expression::rowNumber()->over()->orderBy('score'), 'k'])
                    ->from('users')
                    ->orderBy('k'),
                3,
            ],
            'an expression' => [
                static fn (Connection $connection): Select => $connection->select('id', ['score', 'k'])->from('users')->orderByRaw('k + 0'),
                3,
            ],
            'a join alias' => [
                static fn (Connection $connection): Select => $connection
                    ->select(['users.id', 'id'], 'posts.title')
                    ->from('users')
                    ->join('posts')
                    ->on('posts.user_id', 'users.id')
                    ->orderBy('id'),
                4,
            ],
        ];
    }

    /**
     * @param Closure(Connection): Select $build
     */
    #[DataProvider('sortedStatementProvider')]
    public function testCountAndExistsAgreeWithTheRowsReadWithAndWithoutAMatch(Closure $build, int $rows): void
    {
        $select = $build($this->connection);

        $this->assertCount($rows, $select->get());
        $this->assertSame($rows, $select->count());
        $this->assertTrue($select->exists());

        $select->where('users.id', 0);

        $this->assertSame([], $select->get());
        $this->assertSame(0, $select->count());
        $this->assertFalse($select->exists());
    }

    /**
     * @return array<string, array{Closure(Connection): Select, string, string}>
     */
    public static function readingStatementProvider(): array
    {
        return [
            'a column alias' => [
                static fn (Connection $connection): Select => $connection->select('id', ['score', 'k'])->from('users')->orderBy('k'),
                'id',
                'score',
            ],
            'a column alias and a second term' => [
                static fn (Connection $connection): Select => $connection->select('id', ['score', 'k'])->from('users')->orderBy('k')->orderBy('id'),
                'id',
                'score',
            ],
            'a window alias' => [
                static fn (Connection $connection): Select => $connection
                    ->select('id', [Expression::rowNumber()->over()->orderBy('score'), 'k'])
                    ->from('users')
                    ->orderBy('k'),
                'id',
                'score',
            ],
            'an expression' => [
                static fn (Connection $connection): Select => $connection->select('id', ['score', 'k'])->from('users')->orderByRaw('k + 0'),
                'id',
                'score',
            ],
            'a raw expression alias' => [
                static fn (Connection $connection): Select => $connection->select('id', [Expression::of('score * 2'), 'k'])->from('users')->orderBy('k'),
                'id',
                'score',
            ],
            'a join alias' => [
                static fn (Connection $connection): Select => $connection
                    ->select(['users.id', 'id'], ['users.score', 'k'], 'posts.title')
                    ->from('users')
                    ->join('posts')
                    ->on('posts.user_id', 'users.id')
                    ->orderBy('k')
                    ->orderBy('title'),
                'users.id',
                'users.score',
            ],
        ];
    }

    /**
     * @param Closure(Connection): Select $build
     */
    #[DataProvider('readingStatementProvider')]
    public function testValueAndPluckReadTheRowsGetReadsInItsOrder(Closure $build, string $idColumn, string $scoreColumn): void
    {
        $select = $build($this->connection);
        $ids    = array_column($select->get(), 'id');

        $this->assertNotSame([], $ids);
        $this->assertSame($ids, $select->pluck($idColumn));
        $this->assertSame($ids[0], $select->value($idColumn));

        $select->limit(1)->offset(1);

        $this->assertSame($ids[1], $select->value($idColumn));
        $this->assertSame([$ids[1]], $select->pluck($idColumn));

        $select->where('users.id', 0);

        $this->assertNull($select->value($idColumn));
        $this->assertSame([], $select->pluck($idColumn));
        $this->assertNull($select->sum($scoreColumn));
    }

    /**
     * @param Closure(Connection): Select $build
     */
    #[DataProvider('readingStatementProvider')]
    public function testAggregatesFoldTheRowsGetReads(Closure $build, string $idColumn, string $scoreColumn): void
    {
        $select = $build($this->connection);
        $rows   = \count($select->get());

        // The rows get() reads are the users the conditions match, once per post
        // when joined: 30 + 10 + 20 alone, and 30 + 30 + 10 + 10 joined to posts.
        $expected = $rows === 3
            ? ['sum' => '60', 'avg' => '20.0000', 'min' => 10, 'max' => 30]
            : ['sum' => '80', 'avg' => '20.0000', 'min' => 10, 'max' => 30];

        foreach ($expected as $method => $value) {
            $this->assertSame($value, $select->{$method}($scoreColumn), $method);
        }

        $this->assertSame($rows, \count($select->pluck($idColumn)));
    }

    public function testAggregateOfAnExpressionCarryingDistinctFoldsTheRowsGetReads(): void
    {
        // A window call cannot carry DISTINCT on either server, so an Expression
        // handed to an aggregate is not written as one.
        $this->connection->statement('UPDATE users SET score = 10 WHERE id = 3');

        $select = $this->connection
            ->select('id', [Expression::rowNumber()->over()->orderBy('score'), 'k'])
            ->from('users')
            ->orderBy('k');

        $this->assertSame('40', $select->sum(Expression::of('DISTINCT score')));
    }

    public function testPluckKeysTheRowsGetReadsInItsOrder(): void
    {
        $select = $this->connection->select('id', ['score', 'k'])->from('users')->orderBy('k');

        $this->assertSame([2 => 'bob', 3 => 'carol', 1 => 'alice'], $select->pluck('name', 'id'));

        $windowed = $this->connection
            ->select('id', [Expression::rowNumber()->over()->orderBy('score'), 'k'])
            ->from('users')
            ->orderBy('k');

        $this->assertSame([2 => 'bob', 3 => 'carol', 1 => 'alice'], $windowed->pluck('name', 'id'));
    }

    public function testShortcutsReadTheirOwnColumnWhenACallerColumnTakesItsName(): void
    {
        $select = $this->connection
            ->select(['score', 'sloop_value'], ['name', 'sloop_key'], ['email', 'sloop_aggregate'], [Expression::rowNumber()->over()->orderBy('score'), 'k'])
            ->from('users')
            ->orderBy('k');

        $this->assertSame(2, $select->value('id'));
        $this->assertSame([2, 3, 1], $select->pluck('id'));
        $this->assertSame([2 => 'bob', 3 => 'carol', 1 => 'alice'], $select->pluck('name', 'id'));
        $this->assertSame(3, $select->max('id'));
    }

    public function testShortcutsAgreeWithGetWhenSortedByACallerColumnAliasNamedLikeTheirOwn(): void
    {
        // A plain column under the name a shortcut adds its own column by,
        // sorted by that name: the added column takes another name, so the
        // sort finds the caller's column alone, as it does for get().
        foreach (['sloop_value', 'sloop_key', 'sloop_aggregate', 'sloop_count'] as $alias) {
            // sloop_aggregate and sloop_count are read beside a window call,
            // which the servers do not find ambiguous with a column alias.
            $select = $this->connection
                ->select('id', ['score', $alias], [Expression::rowNumber()->over()->orderBy('score'), 'k'])
                ->from('users')
                ->orderBy('k')
                ->orderBy($alias);

            $this->assertSame([2, 3, 1], array_column($select->get(), 'id'), $alias);
            $this->assertSame(2, $select->value('id'), $alias);
            $this->assertSame([2, 3, 1], $select->pluck('id'), $alias);
            $this->assertSame([2 => 'bob', 3 => 'carol', 1 => 'alice'], $select->pluck('name', 'id'), $alias);
            $this->assertSame('60', $select->sum('score'), $alias);
            $this->assertSame(3, $select->count(), $alias);
        }
    }

    public function testShortcutsAgreeWithGetWhenSortedByACallerWindowNamedLikeTheirOwn(): void
    {
        foreach (['sloop_value', 'sloop_key', 'sloop_aggregate'] as $alias) {
            $select = $this->connection
                ->select('id', [Expression::rowNumber()->over()->orderBy('score'), $alias])
                ->from('users')
                ->orderBy($alias);

            $this->assertSame([2, 3, 1], array_column($select->get(), 'id'), $alias);
            $this->assertSame(2, $select->value('id'), $alias);
            $this->assertSame([2, 3, 1], $select->pluck('id'), $alias);
            $this->assertSame([2 => 'bob', 3 => 'carol', 1 => 'alice'], $select->pluck('name', 'id'), $alias);
            $this->assertSame('60', $select->sum('score'), $alias);
        }
    }

    public function testAggregatesOfAStatementSelectingAnAggregateFoldTheMatchedRowsWhenSortedByItsName(): void
    {
        // D82: a statement whose select list folds its rows keeps today's reading,
        // the matched rows, whether or not it is sorted by a name it gives.
        $unsorted = $this->connection->select([Expression::count(), 'k'])->from('users');
        $sorted   = $this->connection->select([Expression::count(), 'k'])->from('users')->orderBy('k');

        $this->assertSame([['k' => 3]], $sorted->get());

        foreach (['sum' => '60', 'avg' => '20.0000', 'min' => 10, 'max' => 30] as $method => $value) {
            $this->assertSame($value, $unsorted->{$method}('score'), $method);
            $this->assertSame($value, $sorted->{$method}('score'), $method);
        }

        $this->assertNull($sorted->where('id', 0)->sum('score'));
    }

    public function testAggregatesOfAStatementSelectingAnAggregateRefuseASortGetRefuses(): void
    {
        // The sort is an expression, so the statement is checked as written with
        // LIMIT 0 before the total is read without it: the check is what refuses.
        $select = $this->connection->select([Expression::count(), 'k'])->from('users')->orderByRaw('nosuch + 0');

        $read = $this->assertThrows(QueryException::class, static fn (): array => $select->get());

        $this->assertSame(1054, $read->driverCode);

        $refused = $this->assertThrows(QueryException::class, static fn (): mixed => $select->sum('score'));

        $this->assertSame(1054, $refused->driverCode);
    }

    public function testAggregateOfAnExpressionRefusesASortGetRefuses(): void
    {
        $select = $this->connection
            ->select('id', [Expression::rowNumber()->over()->orderBy('score'), 'k'])
            ->from('users')
            ->orderByRaw('k + nosuch');

        $read = $this->assertThrows(QueryException::class, static fn (): array => $select->get());

        $this->assertSame(1054, $read->driverCode);

        $refused = $this->assertThrows(QueryException::class, static fn (): mixed => $select->sum(Expression::of('DISTINCT score')));

        $this->assertSame(1054, $refused->driverCode);
    }

    public function testShortcutsRefuseAnAliasOverlappingEveryColumnAsGetDoes(): void
    {
        $select = $this->connection->select('*', ['score', 'name'])->from('users')->orderBy('name');

        $read = $this->assertThrows(QueryException::class, static fn (): array => $select->get());

        $this->assertSame(1052, $read->driverCode);

        $shortcuts = [
            static fn (): mixed => $select->sum('score'),
            static fn (): mixed => $select->min('score'),
            static fn (): mixed => $select->value('id'),
            static fn (): array => $select->pluck('id'),
            static fn (): array => $select->pluck('name', 'id'),
        ];

        foreach ($shortcuts as $shortcut) {
            $refused = $this->assertThrows(QueryException::class, $shortcut);

            $this->assertSame(1052, $refused->driverCode);
            $this->assertSame($read->sqlState, $refused->sqlState);
        }
    }

    public function testCountAndExistsAgreeWithTheRowsReadWhenSortedByAStatementAlias(): void
    {
        $posts = $this->connection->select(Expression::count())
            ->from('posts')
            ->where('posts.user_id', Expression::of('users.id'));

        $select = $this->connection->select('id', [$posts, 'k'])->from('users')->orderBy('k')->limit(1);

        $this->assertCount(1, $select->get());
        $this->assertSame(3, $select->count());
        $this->assertTrue($select->exists());
        $this->assertSame(0, $select->where('id', 0)->count());
        $this->assertFalse($select->exists());
    }

    public function testCountReadsItsOwnTallyWhenACallerColumnTakesItsName(): void
    {
        $select = $this->connection
            ->select(['score', 'sloop_count'], [Expression::rowNumber()->over()->orderBy('score'), 'k'])
            ->from('users')
            ->orderBy('k');

        $this->assertSame(3, $select->count());
    }

    public function testCountAgreesWithGetWhenSortedByACallerColumnNamedLikeTheTally(): void
    {
        $select = $this->connection
            ->select('id', [Expression::rowNumber()->over()->orderBy('score'), 'sloop_count'])
            ->from('users')
            ->orderBy('sloop_count');

        $this->assertCount(3, $select->get());
        $this->assertSame(3, $select->count());
    }

    public function testCountAndExistsRefuseAnAliasOverlappingEveryColumnAsGetDoes(): void
    {
        // `name` is both the alias and a column `*` brings, so the server
        // cannot tell which one the sort means, whichever shortcut reads it.
        $select = $this->connection->select('*', ['score', 'name'])->from('users')->orderBy('name');

        $read = $this->assertThrows(QueryException::class, static fn (): array => $select->get());

        $this->assertSame(1052, $read->driverCode);

        foreach ([$select->count(...), $select->exists(...)] as $shortcut) {
            $refused = $this->assertThrows(QueryException::class, $shortcut);

            $this->assertSame(1052, $refused->driverCode);
            $this->assertSame($read->sqlState, $refused->sqlState);
        }
    }
}
