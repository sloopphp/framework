<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Database\Query;

use PDO;
use Pdo\Sqlite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Sloop\Database\Connection;
use Sloop\Database\Query\Query;

final class QueryTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function methodProvider(): array
    {
        return [
            'compile'    => ['compile'],
            'execute'    => ['execute'],
            'toSql'      => ['toSql'],
            'toBindings' => ['toBindings'],
            'toRawSql'   => ['toRawSql'],
        ];
    }

    #[DataProvider('methodProvider')]
    public function testAMethodEveryStatementAnswersIsPublicOnTheQueryType(string $method): void
    {
        // Every builder declares these again, so a call never lands on Query's
        // own declaration; what Query's visibility decides is whether code
        // holding a Query may call them at all.
        $this->assertTrue(new ReflectionMethod(Query::class, $method)->isPublic());
    }

    public function testRawSqlIsAnsweredThroughTheQueryType(): void
    {
        $connection = new Connection(new Sqlite('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]), 'query_test');
        $render     = static fn (Query $query): string => $query->toRawSql();

        // The builder's own toRawSql() hands the rendering to Query's, which
        // is what code holding a Query calls into; it has to stay public.
        $this->assertSame(
            'SELECT * FROM `users` WHERE `status` = \'active\'',
            $render($connection->select()->from('users')->where('status', 'active')),
        );
        $this->assertTrue(new ReflectionMethod(Query::class, 'toRawSql')->isPublic());
    }
}
