<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Database;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sloop\Database\Connection;
use Sloop\Database\ConnectionManager;
use Sloop\Database\Exception\DatabaseConnectionException;
use Sloop\Database\Exception\DatabaseException;
use Sloop\Database\Exception\DeadlockException;
use Sloop\Database\Exception\QueryException;
use Sloop\Database\Replica\InMemoryDeadReplicaCache;
use Sloop\Database\Replica\ReplicaSelectorRegistry;
use Sloop\Database\WriteConnectionRoute;
use Sloop\Tests\Support\ThrowsAssertions;
use Sloop\Tests\Unit\Database\Stub\DroppableConnectionFactory;
use Sloop\Tests\Unit\Database\Stub\DroppableSqlite;
use Sloop\Tests\Unit\Database\Stub\FixedReplicaSelector;

final class ConnectionManagerReplicaRecoveryTest extends TestCase
{
    use ThrowsAssertions;

    private DroppableSqlite $first;

    private DroppableSqlite $second;

    private DroppableSqlite $primary;

    private DroppableConnectionFactory $factory;

    protected function setUp(): void
    {
        $this->first   = $this->databaseHolding(1);
        $this->second  = $this->databaseHolding(2);
        $this->primary = $this->databaseHolding(3);
    }

    private function databaseHolding(int $id): DroppableSqlite
    {
        $handle = DroppableSqlite::open();
        $handle->exec('CREATE TABLE t (id INTEGER)');
        $handle->exec('INSERT INTO t (id) VALUES (' . $id . ')');

        return $handle;
    }

    /**
     * @param list<array{string, int}> $replicas Host and port of each replica, port 0 for none
     */
    private function managerOver(array $replicas = [['replica-a.internal', 0], ['replica-b.internal', 0]], ?InMemoryDeadReplicaCache $deadCache = null): ConnectionManager
    {
        $factory = $this->factory = new DroppableConnectionFactory();
        $factory->serve('primary.internal', 0, $this->primary);
        $factory->serve($replicas[0][0], $replicas[0][1], $this->first);
        $factory->serve($replicas[1][0], $replicas[1][1], $this->second);

        $read = [];
        foreach ($replicas as [$host, $port]) {
            $read[] = $port === 0 ? ['host' => $host] : ['host' => $host, 'port' => $port];
        }

        return new ConnectionManager(
            defaultName: 'master',
            configs: [
                'master' => [
                    'driver'       => 'mysql',
                    'host'         => 'primary.internal',
                    'database'     => 'app',
                    'health_check' => false,
                    'read'         => $read,
                ],
            ],
            factory: $factory,
            replicaSelectors: new ReplicaSelectorRegistry(['random' => new FixedReplicaSelector()]),
            deadCache: $deadCache ?? new InMemoryDeadReplicaCache(),
        );
    }

    private function idOfHeldReplica(ConnectionManager $manager): int
    {
        $row = $manager->connection(writable: false)->query('SELECT id FROM t')->first();
        $this->assertIsArray($row);
        $id = $row['id'];
        $this->assertIsInt($id);

        return $id;
    }

    public function testAReplicaThatAProbeFoundDownIsNotHandedOutAgain(): void
    {
        $manager = $this->managerOver();
        $held    = $manager->connection(writable: false);

        $this->first->gone = true;
        $manager->probeReplicas();

        $this->assertNotSame($held, $manager->connection(writable: false));
        $this->assertSame(2, $this->idOfHeldReplica($manager));
    }

    public function testAReplicaThatAProbeFoundHealthyKeepsItsHeldConnection(): void
    {
        $manager = $this->managerOver();
        $held    = $manager->connection(writable: false);

        $manager->probeReplicas();

        $this->assertSame($held, $manager->connection(writable: false));
    }

    public function testAnotherReplicaFoundDownDoesNotTakeTheHeldOneAway(): void
    {
        $manager = $this->managerOver();
        $held    = $manager->connection(writable: false);

        $this->second->gone = true;
        $manager->probeReplicas();

        $this->assertSame($held, $manager->connection(writable: false));
    }

    public function testAnotherPortOnTheSameHostDoesNotTakeTheHeldReplicaAway(): void
    {
        $manager = $this->managerOver([['replica.internal', 3307], ['replica.internal', 3308]]);
        $held    = $manager->connection(writable: false);

        $this->second->gone = true;
        $manager->probeReplicas();

        $this->assertSame($held, $manager->connection(writable: false));
    }

    public function testTheHeldReplicaIsLeftWhenItsHostAndPortAreTheOneFoundDown(): void
    {
        $manager = $this->managerOver([['replica.internal', 3307], ['replica.internal', 3308]]);
        $held    = $manager->connection(writable: false);

        $this->first->gone = true;
        $manager->probeReplicas();

        $this->assertNotSame($held, $manager->connection(writable: false));
    }

    public function testAHeldReplicaThatFailsAQueryWithAConnectionErrorIsLeftForAnotherOne(): void
    {
        $manager = $this->managerOver();
        $this->assertSame(1, $this->idOfHeldReplica($manager));

        $this->first->gone = true;
        $this->assertThrows(DatabaseConnectionException::class, fn () => $this->idOfHeldReplica($manager));

        $this->assertSame(2, $this->idOfHeldReplica($manager));
    }

    public function testASelectThatMeetsAConnectionErrorRunsOnceMoreOnAnotherReplica(): void
    {
        $manager = $this->managerOver();
        $this->assertSame(1, $this->idOfHeldReplica($manager));

        $this->first->gone = true;

        $this->assertSame([['id' => 2]], $manager->select('id')->from('t')->get());
    }

    public function testASelectThatMeetsAnIdleDisconnectRunsOnceMoreOnAnotherReplica(): void
    {
        $manager = $this->managerOver();
        $this->assertSame(1, $this->idOfHeldReplica($manager));

        $this->first->serverVersion = '8.0.46';
        $this->first->failNextWith  = 4031;

        $this->assertSame([['id' => 2]], $manager->select('id')->from('t')->get());
    }

    public function testASelectThatMeetsError4031OnMariaDbIsNotRunAgain(): void
    {
        $manager = $this->managerOver();
        $this->assertSame(1, $this->idOfHeldReplica($manager));

        $this->first->serverVersion = '10.11.18-MariaDB';
        $this->first->failNextWith  = 4031;

        $this->assertThrows(QueryException::class, static fn () => $manager->select('id')->from('t')->get());
        $this->assertSame(1, $this->first->turnedAway);
    }

    public function testASelectIsNotRunAgainWhenTheOtherReplicaFailsToo(): void
    {
        $manager = $this->managerOver();
        $this->assertSame(1, $this->idOfHeldReplica($manager));

        $this->first->gone          = true;
        $this->second->failNextWith = 2006;

        $this->assertThrows(DatabaseConnectionException::class, static fn () => $manager->select('id')->from('t')->get());
        $this->assertSame(1, $this->second->turnedAway);
    }

    public function testAStatementOnAFixedConnectionIsNotRunAgain(): void
    {
        $manager    = $this->managerOver();
        $connection = $manager->connection(writable: false);
        $connection->query('SELECT 1');

        $this->first->gone = true;

        $this->assertThrows(DatabaseConnectionException::class, static fn () => $connection->select('id')->from('t')->get());
    }

    public function testASelectInsideATransactionIsNotMovedToAnotherReplica(): void
    {
        $manager = $this->managerOver();
        $held    = $manager->connection(writable: false);
        $held->begin();

        $this->first->gone = true;
        $this->assertThrows(DatabaseConnectionException::class, static fn () => $manager->select('id')->from('t')->get());

        $this->assertSame($held, $manager->connection(writable: false));
        $this->assertSame(1, $this->first->turnedAway);
    }

    public function testAHeldReplicaIsLeftOnceItsTransactionIsRolledBackEvenWhenTheRollbackFails(): void
    {
        $manager = $this->managerOver();
        $held    = $manager->connection(writable: false);
        $held->begin();

        $this->first->gone = true;
        $this->assertThrows(DatabaseConnectionException::class, static fn () => $held->query('SELECT 1'));
        $this->assertThrows(DatabaseConnectionException::class, static fn () => $held->rollback());

        $this->assertNotSame($held, $manager->connection(writable: false));
        $this->assertSame(2, $this->idOfHeldReplica($manager));
    }

    public function testAHeldReplicaIsLeftOnceItsTransactionIsCommittedEvenWhenTheCommitFails(): void
    {
        $manager = $this->managerOver();
        $held    = $manager->connection(writable: false);
        $held->begin();

        $this->first->gone = true;
        $this->assertThrows(DatabaseConnectionException::class, static fn () => $held->commit());

        $this->assertNotSame($held, $manager->connection(writable: false));
    }

    public function testAHeldReplicaIsLeftWhenItsServerGoesAwayInsideTransaction(): void
    {
        $manager = $this->managerOver();
        $held    = $manager->connection(writable: false);

        $this->assertThrows(DatabaseConnectionException::class, function () use ($held): void {
            $held->transaction(function (Connection $connection): void {
                $this->first->gone = true;
                $connection->query('SELECT 1');
            });
        });

        $this->assertNotSame($held, $manager->connection(writable: false));
        $this->assertSame(2, $this->idOfHeldReplica($manager));
    }

    public function testAHeldReplicaIsLeftWhenItsServerGoesAwayJustBeforeTheCommitInsideTransaction(): void
    {
        $manager = $this->managerOver();
        $held    = $manager->connection(writable: false);

        $this->assertThrows(DatabaseConnectionException::class, function () use ($held): void {
            $held->transaction(function (): void {
                $this->first->gone = true;
            });
        });

        $this->assertNotSame($held, $manager->connection(writable: false));
    }

    public function testAHeldReplicaStaysWhenItsProbeFailsInTheMiddleOfATransaction(): void
    {
        $manager = $this->managerOver();
        $held    = $manager->connection(writable: false);
        $held->begin();

        $this->first->gone = true;
        $manager->probeReplicas();

        $this->assertSame($held, $manager->connection(writable: false));
    }

    public function testAStatementErrorDoesNotLeaveTheReplica(): void
    {
        $manager = $this->managerOver();
        $held    = $manager->connection(writable: false);

        $this->assertThrows(QueryException::class, static fn () => $held->query('SELECT * FROM missing'));

        $this->assertSame($held, $manager->connection(writable: false));
    }

    /**
     * @return array<string, array{int}>
     */
    public static function refusalCodes(): array
    {
        return ['no access to the database' => [1044], 'credentials refused' => [1045], 'database missing' => [1049]];
    }

    #[DataProvider('refusalCodes')]
    public function testAStatementTheServerRefusesDoesNotLeaveTheReplicaNorRunAgain(int $code): void
    {
        $manager = $this->managerOver();
        $held    = $manager->connection(writable: false);

        $this->first->failNextWith = $code;
        $this->assertThrows(DatabaseConnectionException::class, static fn () => $manager->select('id')->from('t')->get());

        $this->assertSame($held, $manager->connection(writable: false));
        $this->assertSame(1, $this->first->turnedAway);
    }

    public function testASelectIsNotRunOnThePrimaryWhenNoOtherReplicaIsLeft(): void
    {
        $deadCache = new InMemoryDeadReplicaCache();
        $deadCache->markServerDead('replica-b.internal', 3306, 300);
        $manager = $this->managerOver(deadCache: $deadCache);
        $this->assertSame(1, $this->idOfHeldReplica($manager));

        $this->first->gone           = true;
        $this->primary->failNextWith = 2006;

        $this->assertThrows(DatabaseConnectionException::class, static fn () => $manager->select('id')->from('t')->get());
        $this->assertSame(0, $this->primary->turnedAway);
    }

    public function testAConnectionOfItsOwnStillReportsALostServer(): void
    {
        $connection = new Connection($this->first, 'alone');

        $this->first->gone = true;

        $this->assertThrows(DatabaseConnectionException::class, static fn () => $connection->query('SELECT 1'));
    }

    public function testALostSessionLeavesTheReplicaWithoutMarkingItDead(): void
    {
        $deadCache = new InMemoryDeadReplicaCache();
        $manager   = $this->managerOver(deadCache: $deadCache);
        $this->assertSame(1, $this->idOfHeldReplica($manager));

        $this->first->cut = true;

        $this->assertSame([['id' => 2]], $manager->select('id')->from('t')->get());
        $this->assertFalse($deadCache->isDead('replica-a.internal', 3306, 'master'));
    }

    public function testTheReplicaLeftOutIsChosenAgainTheTimeAfter(): void
    {
        $manager = $this->managerOver();
        $this->assertSame(1, $this->idOfHeldReplica($manager));

        $this->first->cut = true;
        $this->assertSame([['id' => 2]], $manager->select('id')->from('t')->get());
        $this->second->cut = true;

        $this->assertSame([['id' => 1]], $manager->select('id')->from('t')->get());
    }

    public function testAServerThatIsDownIsMarkedOnceConnectingToItFails(): void
    {
        $deadCache = new InMemoryDeadReplicaCache();
        $manager   = $this->managerOver(deadCache: $deadCache);
        $this->assertSame(1, $this->idOfHeldReplica($manager));

        $this->first->gone = true;
        $this->assertSame([['id' => 2]], $manager->select('id')->from('t')->get());
        $this->assertFalse($deadCache->isDead('replica-a.internal', 3306, 'master'));

        $this->second->cut           = true;
        $this->primary->failNextWith = 2006;
        $this->assertThrows(DatabaseConnectionException::class, static fn () => $manager->select('id')->from('t')->get());

        $this->assertTrue($deadCache->isDead('replica-a.internal', 3306, 'master'));
        $this->assertSame(0, $this->primary->turnedAway);
    }

    public function testTheLostReplicaIsConnectedToAgainWhenNoOtherOneCanBeReached(): void
    {
        $manager = $this->managerOver();
        $this->assertSame(1, $this->idOfHeldReplica($manager));

        $this->first->cut   = true;
        $this->second->gone = true;

        $e = $this->assertThrows(DatabaseConnectionException::class, static fn () => $manager->select('id')->from('t')->get());

        $this->assertSame(2006, $e->driverCode);
        $this->assertSame(1, $this->idOfHeldReplica($manager));
    }

    public function testAReplicaThatFailedToConnectIsNotTriedAgainInTheSameChoice(): void
    {
        $manager = $this->managerOver();
        $this->assertSame(1, $this->idOfHeldReplica($manager));

        $this->first->gone  = true;
        $this->second->gone = true;

        $this->assertThrows(DatabaseConnectionException::class, static fn () => $manager->select('id')->from('t')->get());

        $this->assertSame(1, $this->factory->attempts('replica-b.internal', 0));
    }

    public function testAPrimaryWhoseSessionWasCutIsLetGoAndOpenedAgain(): void
    {
        $manager = $this->managerOver();
        $manager->connection(writable: true)->statement('INSERT INTO t (id) VALUES (9)');

        $this->primary->cut = true;
        $this->assertThrows(DatabaseConnectionException::class, static fn () => $manager->connection(writable: true)->statement('INSERT INTO t (id) VALUES (10)'));

        $manager->connection(writable: true)->statement('INSERT INTO t (id) VALUES (11)');

        $this->assertSame(2, $this->factory->attempts('primary.internal', 0));
        $this->assertSame([['id' => 3], ['id' => 9], ['id' => 11]], $manager->connection(writable: true)->query('SELECT id FROM t ORDER BY id')->asArray());
    }

    public function testAPrimaryThatMeetsAStatementErrorIsKept(): void
    {
        $manager = $this->managerOver();
        $manager->connection(writable: true)->statement('INSERT INTO t (id) VALUES (9)');

        $this->primary->failNextWith = 1213;
        $this->assertThrows(DeadlockException::class, static fn () => $manager->connection(writable: true)->statement('INSERT INTO t (id) VALUES (10)'));
        $manager->connection(writable: true)->statement('INSERT INTO t (id) VALUES (11)');

        $this->assertSame(1, $this->factory->attempts('primary.internal', 0));
    }

    public function testAPrimaryCutInsideATransactionIsKeptUntilTheTransactionEnds(): void
    {
        $manager = $this->managerOver();
        $primary = $manager->connection(writable: true);
        $primary->begin();

        $this->primary->cut = true;
        $this->assertThrows(DatabaseConnectionException::class, static fn () => $primary->statement('INSERT INTO t (id) VALUES (10)'));

        $this->assertSame($primary, $manager->connection(writable: true));
        $this->assertSame(1, $this->factory->attempts('primary.internal', 0));

        $this->assertThrows(DatabaseConnectionException::class, static fn () => $primary->rollback());

        $this->assertNotSame($primary, $manager->connection(writable: true));
        $this->assertSame(2, $this->factory->attempts('primary.internal', 0));
    }

    public function testASelectIsRunOnceMoreOnAnotherReplicaAfterThePrimaryTransactionWasLost(): void
    {
        $manager = $this->managerOver();
        $this->assertSame(1, $this->idOfHeldReplica($manager));
        $primary = $manager->connection(writable: true);
        $primary->begin();
        $this->primary->cut = true;
        $this->assertThrows(DatabaseConnectionException::class, static fn () => $primary->rollback());

        $this->first->gone = true;

        $this->assertSame([['id' => 2]], $manager->select('id')->from('t')->get());
    }

    public function testASelectOnThePrimaryInATransactionIsNotMovedToAReplica(): void
    {
        $manager = $this->managerOver();
        $manager->connection(writable: true)->begin();

        $this->primary->cut = true;

        $this->assertThrows(DatabaseConnectionException::class, static fn () => $manager->select('id')->from('t')->get());
        $this->assertSame(0, $this->factory->attempts('replica-a.internal', 0));
    }

    public function testTheLostReplicaIsTriedAfterTheOthersEvenWhenItComesFirst(): void
    {
        $manager = $this->managerOver();
        $held    = $manager->connection(writable: false);

        $this->first->cut = true;
        $this->assertThrows(DatabaseConnectionException::class, static fn () => $held->query('SELECT 1'));

        $this->assertSame(2, $this->idOfHeldReplica($manager));
    }

    public function testAnOversizedStatementRunTwiceOverAFixedConnectionNeverReachesThePrimary(): void
    {
        $manager            = $this->managerOver([['replica-a.internal', 0], ['replica-b.internal', 0]], new InMemoryDeadReplicaCache());
        $this->second->gone = true;
        $this->primary->failNextWith = 2006;
        $this->assertSame(1, $this->idOfHeldReplica($manager));

        for ($i = 0; $i < 3; $i++) {
            $this->first->failNextWith = 2006;
            $this->assertThrows(DatabaseConnectionException::class, static fn () => $manager->connection(writable: false)->query('SELECT 1'));
        }

        $this->assertSame(0, $this->primary->turnedAway);
    }

    public function testAHeldReplicaIsLeftWhenTheRollbackOfTransactionFails(): void
    {
        $manager = $this->managerOver();
        $held    = $manager->connection(writable: false);

        $this->assertThrows(RuntimeException::class, function () use ($held): void {
            $held->transaction(function (): void {
                $this->first->cut = true;

                throw new RuntimeException('not from the database');
            });
        });

        $this->assertNotSame($held, $manager->connection(writable: false));
    }

    public function testATransactionOpenedBySqlAfterACommitIsNotMovedToAnotherReplica(): void
    {
        $manager = $this->managerOver();
        $held    = $manager->connection(writable: false);
        $held->begin();
        $held->commit();
        $held->statement('BEGIN');

        $this->first->cut = true;
        $this->assertThrows(DatabaseConnectionException::class, static fn () => $held->query('SELECT 1'));

        $this->assertSame($held, $manager->connection(writable: false));
    }

    /**
     * @return array<string, array{'commit'|'rollback'}>
     */
    public static function closingMethods(): array
    {
        return ['commit' => ['commit'], 'rollback' => ['rollback']];
    }

    /**
     * @param 'commit'|'rollback' $close
     */
    #[DataProvider('closingMethods')]
    public function testACloseThatFailedWhileTheConnectionWasUpDoesNotEndALaterWait(string $close): void
    {
        $manager = $this->managerOver();
        $held    = $manager->connection(writable: false);
        $held->begin();

        $this->first->failNextWith = 1213;
        $this->assertThrows(DatabaseException::class, static fn () => $held->{$close}());
        $this->first->cut = true;
        $this->assertThrows(DatabaseConnectionException::class, static fn () => $held->query('SELECT 1'));

        $this->assertSame($held, $manager->connection(writable: false));
    }

    public function testBeginningAgainForgetsAnEarlierCloseThatFailed(): void
    {
        $manager = $this->managerOver();
        $held    = $manager->connection(writable: false);
        $held->begin();

        $this->first->gone = true;
        $manager->probeReplicas();
        $this->first->gone = false;

        $this->first->failNextWith = 1213;
        $this->assertThrows(DatabaseException::class, static fn () => $held->commit());
        $held->rollback();
        $held->begin();

        $this->assertSame($held, $manager->connection(writable: false));
    }

    public function testAHeldReplicaIsLeftOnceItsTransactionIsCommittedAfterAProbeFoundItsServerDown(): void
    {
        $manager = $this->managerOver();
        $held    = $manager->connection(writable: false);
        $held->begin();

        $this->first->gone = true;
        $manager->probeReplicas();
        $this->first->gone = false;
        $held->commit();

        $this->assertNotSame($held, $manager->connection(writable: false));
    }

    public function testAHeldReplicaIsLeftOnceATransactionOpenedBySqlIsCommittedOnALostConnection(): void
    {
        $manager = $this->managerOver();
        $held    = $manager->connection(writable: false);
        $held->statement('BEGIN');

        $this->first->cut = true;
        $this->assertThrows(DatabaseConnectionException::class, static fn () => $held->query('SELECT 1'));
        $this->assertSame($held, $manager->connection(writable: false));
        $this->assertThrows(DatabaseConnectionException::class, static fn () => $held->commit());

        $this->assertNotSame($held, $manager->connection(writable: false));
    }

    public function testAHeldReplicaStaysWhenACommitFailsWithAnotherErrorAfterAProbeFoundItsServerDown(): void
    {
        $manager = $this->managerOver();
        $held    = $manager->connection(writable: false);
        $held->begin();

        $this->first->gone = true;
        $manager->probeReplicas();
        $this->first->gone = false;

        $this->first->failNextWith = 1213;
        $this->assertThrows(DatabaseException::class, static fn () => $held->commit());

        $this->assertSame($held, $manager->connection(writable: false));
    }

    public function testTheWriteRouteRunsAReadOnThePrimary(): void
    {
        $manager = $this->managerOver();

        $id = new WriteConnectionRoute($manager)->runRead(static function (Connection $connection): mixed {
            $row = $connection->query('SELECT id FROM t')->first();

            return $row['id'] ?? null;
        });

        $this->assertSame(3, $id);
    }
}
