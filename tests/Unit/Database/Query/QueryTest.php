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
        // Every builder declares these again, and a call is dispatched to the
        // builder's declaration whatever type the caller holds. Query's own
        // visibility shows only to static analysis: code that names Query as
        // its type may call these only if Query declares them public.
        $this->assertTrue(new ReflectionMethod(Query::class, $method)->isPublic());
    }

    public function testRawSqlIsAnsweredThroughTheQueryType(): void
    {
        $connection = new Connection(new Sqlite('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]), 'query_test');
        $render     = static fn (Query $query): string => $query->toRawSql();

        // The call runs the body of Query::toRawSql(), which each builder
        // reaches through parent::, so mutation testing runs this class's tests
        // against mutations of that method. The call would still work were the method protected,
        // since it is dispatched to the builder's public declaration; the
        // visibility itself is checked by reflection.
        $this->assertSame(
            'SELECT * FROM `users` WHERE `status` = \'active\'',
            $render($connection->select()->from('users')->where('status', 'active')),
        );
        $this->assertTrue(new ReflectionMethod(Query::class, 'toRawSql')->isPublic());
    }
}
