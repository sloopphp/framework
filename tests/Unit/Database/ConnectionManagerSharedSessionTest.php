<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Database;

use ArrayObject;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Sloop\Database\Config\ValidatedConfig;
use Sloop\Database\Connection;
use Sloop\Database\ConnectionManager;
use Sloop\Database\Exception\QueryException;
use Sloop\Database\Factory\ConnectionFactory;
use Sloop\Database\IsolationLevel;
use Sloop\Database\Replica\InMemoryDeadReplicaCache;
use Sloop\Database\Replica\ReplicaSelectorRegistry;
use Sloop\Tests\Support\ThrowsAssertions;
use Sloop\Tests\Unit\Database\Stub\FixedReplicaSelector;

final class ConnectionManagerSharedSessionTest extends TestCase
{
    use ThrowsAssertions;

    private const string DROP = 'ROLLBACK AND NO CHAIN NO RELEASE';

    /**
     * @param ArrayObject<int, string> $calls Every statement the handle is asked to run
     */
    private function recordingPdo(ArrayObject $calls, bool $persistent): Stub&PDO
    {
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('execute')->willReturn(true);
        $statement->method('rowCount')->willReturn(0);

        $pdo = $this->createStub(PDO::class);
        $pdo->method('getAttribute')->willReturn($persistent);
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->method('exec')->willReturnCallback(static function (string $sql) use ($calls): int {
            $calls[] = $sql;

            return 0;
        });
        $pdo->method('prepare')->willReturnCallback(static function (string $sql) use ($calls, $statement): PDOStatement {
            $calls[] = $sql;

            return $statement;
        });

        return $pdo;
    }

    /**
     * A handle whose BEGIN fails and whose ROLLBACK right after it fails too.
     */
    private function failingPdo(): Stub&PDO
    {
        /** @var ArrayObject<int, string> $calls */
        $calls              = new ArrayObject();
        $failure            = new PDOException('rollback broken');
        $failure->errorInfo = ['HY000', 9998, 'y'];

        $pdo = $this->createStub(PDO::class);
        $pdo->method('getAttribute')->willReturn(true);
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->method('exec')->willReturnCallback(static function (string $sql) use ($calls, $failure): int {
            $calls[] = $sql;

            if (\array_slice($calls->getArrayCopy(), -2) === ['SET TRANSACTION ISOLATION LEVEL SERIALIZABLE', self::DROP]) {
                throw $failure;
            }

            return 0;
        });
        $pdo->method('beginTransaction')->willThrowException(new PDOException('begin broken'));

        return $pdo;
    }

    /**
     * A manager over a pool whose primary and replica Connections are handed out in the order they are asked for.
     *
     * @param array<string, mixed> $replica  Settings of the replica entry, over what it inherits from the primary
     * @param list<Connection>     $handouts
     */
    private function managerOver(bool $persistent, array $replica, array $handouts): ConnectionManager
    {
        $factory = new class ($handouts) implements ConnectionFactory {
            /**
             * @param list<Connection> $handouts
             */
            public function __construct(private array $handouts)
            {
            }

            public function make(ValidatedConfig $config, string $name, bool $persistent): Connection
            {
                return array_shift($this->handouts) ?? throw new \LogicException('no Connection left to hand out');
            }
        };

        return new ConnectionManager(
            defaultName: 'master',
            configs: [
                'master' => [
                    'driver'       => 'mysql',
                    'host'         => 'db.internal',
                    'database'     => 'app',
                    'username'     => 'abc',
                    'password'     => 'def',
                    'persistent'   => $persistent,
                    'health_check' => false,
                    'read'         => [$replica],
                ],
            ],
            factory: $factory,
            replicaSelectors: new ReplicaSelectorRegistry(['random' => new FixedReplicaSelector()]),
            deadCache: new InMemoryDeadReplicaCache(),
        );
    }

    /**
     * @return array<string, array{bool, array<string, mixed>, bool}>
     */
    public static function pools(): array
    {
        return [
            'persistent, replica on the primary\'s DSN'     => [true, ['host' => 'db.internal'], true],
            'persistent, replica on another port'          => [true, ['host' => 'db.internal', 'port' => 3307], false],
            'persistent, replica on another database'      => [true, ['host' => 'db.internal', 'database' => 'other'], false],
            'persistent, replica with another user'        => [true, ['host' => 'db.internal', 'username' => 'reader'], false],
            'persistent, replica with another password'    => [true, ['host' => 'db.internal', 'password' => 'other'], false],
            'persistent, user and password split elsewhere' => [true, ['host' => 'db.internal', 'username' => 'abcd', 'password' => 'ef'], false],
            'persistent, database and user split elsewhere' => [true, ['host' => 'db.internal', 'database' => 'appa', 'username' => 'bc'], false],
            'not persistent, replica on the primary\'s DSN' => [false, ['host' => 'db.internal'], false],
        ];
    }

    /**
     * @param array<string, mixed> $replica
     */
    #[DataProvider('pools')]
    public function testOnlyConnectionsOfOneDsnDropTheLevelAnotherFailedToDrop(bool $persistent, array $replica, bool $shares): void
    {
        /** @var ArrayObject<int, string> $calls */
        $calls   = new ArrayObject();
        $primary = new Connection($this->failingPdo(), 'primary');
        $reader  = new Connection($this->recordingPdo($calls, $persistent), 'replica');
        $manager = $this->managerOver($persistent, $replica, [$primary, $reader]);

        $writing = $manager->connection(writable: true);
        $reading = $manager->connection(writable: false);
        $reading->statement('SELECT 1');
        $this->assertThrows(QueryException::class, static fn () => $writing->begin(IsolationLevel::Serializable));
        $reading->statement('SELECT 2');

        $first = $persistent ? [self::DROP, 'SET SESSION max_execution_time = DEFAULT'] : [];
        $this->assertSame(
            [...$first, 'SELECT 1', ...($shares ? [self::DROP] : []), 'SELECT 2'],
            $calls->getArrayCopy(),
        );
    }
}
