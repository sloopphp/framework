<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Database;

use Closure;
use PDO;
use Pdo\Sqlite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sloop\Database\Connection;
use Sloop\Database\Exception\QueryException;
use Sloop\Tests\Support\ThrowsAssertions;

final class ExceptionBindingRedactionTest extends TestCase
{
    use ThrowsAssertions;

    private const string SECRET = 'SECRET-VALUE';

    private Connection $connection;

    private string|false $ignoreArgs;

    protected function setUp(): void
    {
        // Without this, getTrace() carries no arguments and the trace assertions pass vacuously.
        $this->ignoreArgs = ini_set('zend.exception_ignore_args', '0');

        $sqlite = new Sqlite('sqlite::memory:', null, null, [
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_ERRMODE          => PDO::ERRMODE_EXCEPTION,
        ]);
        $sqlite->exec('CREATE TABLE users (name TEXT NOT NULL UNIQUE)');
        $sqlite->createFunction('version', static fn (): string => '10.11.11-MariaDB');

        $this->connection = new Connection($sqlite, 'test_conn');
        $this->connection->statement('INSERT INTO users (name) VALUES (?)', [self::SECRET]);
    }

    protected function tearDown(): void
    {
        ini_set('zend.exception_ignore_args', (string) $this->ignoreArgs);
    }

    private function containsSecret(mixed $value): bool
    {
        if (\is_array($value)) {
            foreach ($value as $item) {
                if ($this->containsSecret($item)) {
                    return true;
                }
            }

            return false;
        }

        return $value === self::SECRET;
    }

    /**
     * @return iterable<string, array{Closure(Connection): mixed, array<int|string, mixed>, array<int|string, mixed>}>
     */
    public static function failingCalls(): iterable
    {
        yield 'query with positional bindings' => [
            static fn (Connection $connection): mixed => $connection->query('SELECT * FROM missing WHERE name = ?', [self::SECRET]),
            [self::SECRET],
            ['[redacted]'],
        ];

        yield 'statement with named bindings' => [
            static fn (Connection $connection): mixed => $connection->statement('INSERT INTO users (name) VALUES (:name)', ['name' => self::SECRET]),
            ['name' => self::SECRET],
            ['name' => '[redacted]'],
        ];

        yield 'chunked insert' => [
            static fn (Connection $connection): mixed => $connection->insertChunked('users', [['name' => self::SECRET]], 10),
            [self::SECRET],
            ['[redacted]'],
        ];
    }

    /**
     * @param Closure(Connection): mixed $call
     * @param array<int|string, mixed>   $kept
     * @param array<int|string, mixed>   $redacted
     */
    #[DataProvider('failingCalls')]
    public function testExceptionKeepsBindingsByDefault(Closure $call, array $kept, array $redacted): void
    {
        $e = $this->assertThrows(QueryException::class, fn () => $call($this->connection));

        $this->assertSame($kept, $e->bindings);
    }

    /**
     * @param Closure(Connection): mixed $call
     * @param array<int|string, mixed>   $kept
     * @param array<int|string, mixed>   $redacted
     */
    #[DataProvider('failingCalls')]
    public function testExceptionHoldsRedactedBindingsOnARedactingConnection(Closure $call, array $kept, array $redacted): void
    {
        $this->connection->redactExceptionBindings();

        $e = $this->assertThrows(QueryException::class, fn () => $call($this->connection));

        $this->assertSame($redacted, $e->bindings);
    }

    /**
     * @param Closure(Connection): mixed $call
     * @param array<int|string, mixed>   $kept
     * @param array<int|string, mixed>   $redacted
     */
    #[DataProvider('failingCalls')]
    public function testTraceArgumentsOfSloopFramesCarryNoBindingValue(Closure $call, array $kept, array $redacted): void
    {
        $e = $this->assertThrows(QueryException::class, fn () => $call($this->connection));

        $arguments = [];
        $leaking   = [];
        foreach ($e->getTrace() as $frame) {
            if (!str_starts_with($frame['class'] ?? '', 'Sloop\\Database\\')) {
                continue;
            }

            foreach ($frame['args'] ?? [] as $argument) {
                $arguments[] = $argument;
                if ($this->containsSecret($argument)) {
                    $leaking[] = $frame['function'];
                }
            }
        }

        $this->assertNotSame([], $arguments);
        $this->assertSame([], $leaking);
    }
}
