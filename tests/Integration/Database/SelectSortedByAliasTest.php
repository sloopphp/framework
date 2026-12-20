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
