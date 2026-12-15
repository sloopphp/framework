<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Database;

use Closure;
use PDO;
use Pdo\Sqlite;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionFunction;
use SensitiveParameterValue;
use Sloop\Database\Connection;
use Sloop\Database\Exception\QueryException;
use Sloop\Database\Query\Expression;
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

    private function holdsSecret(mixed $value, int $depth = 0): bool
    {
        if (\is_string($value)) {
            return str_contains($value, self::SECRET);
        }

        // A dumper shows nothing of a SensitiveParameterValue, though the property is there.
        // The depth limit stops the walk in an object graph that refers back to itself;
        // anything nested deeper than that is not looked at.
        if ($value instanceof SensitiveParameterValue || $depth > 8) {
            return false;
        }

        // A closure keeps what it captured where an array cast does not reach.
        $members = match (true) {
            $value instanceof Closure => new ReflectionFunction($value)->getStaticVariables(),
            \is_array($value), \is_object($value) => (array) $value,
            default => [],
        };

        foreach ($members as $member) {
            if ($this->holdsSecret($member, $depth + 1)) {
                return true;
            }
        }

        return false;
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

        yield 'chunked insert without an atomic batch' => [
            static fn (Connection $connection): mixed => $connection->insertChunked('users', [['name' => self::SECRET]], 10, false),
            [self::SECRET],
            ['[redacted]'],
        ];

        yield 'insert builder' => [
            static fn (Connection $connection): mixed => $connection->insert('users')->values([['name' => self::SECRET]])->execute(),
            [self::SECRET],
            ['[redacted]'],
        ];

        foreach (['sum', 'avg', 'min', 'max'] as $aggregate) {
            yield $aggregate . ' over an expression' => [
                static fn (Connection $connection): mixed => $connection->select()->from('missing')->{$aggregate}(Expression::of('?', [self::SECRET])),
                [self::SECRET],
                ['[redacted]'],
            ];
        }

        yield 'second page of chunkById' => [
            static fn (Connection $connection): mixed => $connection->select()->from('users')->chunkById(1, static function () use ($connection): bool {
                $connection->statement('DROP TABLE users');

                return true;
            }, 'name'),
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
                // The chained PDOException is left as PDO built it (only Sloop's own arguments are covered).
                if (!$argument instanceof PDOException && $this->holdsSecret($argument)) {
                    $leaking[] = $frame['function'];
                }
            }
        }

        $this->assertNotSame([], $arguments);
        $this->assertSame([], $leaking);
    }
}
