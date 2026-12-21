<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Database\Factory;

use ArrayObject;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sloop\Database\Config\ValidatedConfig;
use Sloop\Database\Connection;
use Sloop\Database\Exception\DatabaseConnectionException;
use Sloop\Database\Factory\PdoConnectionFactory;
use Sloop\Tests\Support\ThrowsAssertions;

final class PdoConnectionFactoryTest extends TestCase
{
    use ThrowsAssertions;

    private const string READ_TIMEOUT_INI = 'mysqlnd.net_read_timeout';

    private string|false $savedReadTimeout = false;

    protected function setUp(): void
    {
        $this->savedReadTimeout = \ini_get(self::READ_TIMEOUT_INI);
        // A value that differs from both PHP's default and the configs below,
        // so "put back" cannot be satisfied by the default by accident.
        ini_set(self::READ_TIMEOUT_INI, '777');
    }

    protected function tearDown(): void
    {
        if ($this->savedReadTimeout !== false) {
            ini_set(self::READ_TIMEOUT_INI, $this->savedReadTimeout);
        }
    }

    private static function config(?int $readTimeoutSeconds, int $port = 3306): ValidatedConfig
    {
        return new ValidatedConfig(
            driver: 'mysql',
            host: '127.0.0.1',
            port: $port,
            database: 'nope',
            username: 'user',
            password: 'pass',
            charset: null,
            collation: null,
            connectTimeoutSeconds: 1,
            readTimeoutSeconds: $readTimeoutSeconds,
            options: [],
        );
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function persistentProvider(): iterable
    {
        yield 'not persistent' => [false];
        yield 'persistent' => [true];
    }

    #[DataProvider('persistentProvider')]
    public function testAConnectionThatCannotBeReachedIsReportedUnderThePoolName(bool $persistent): void
    {
        $config = self::config(null, 1);

        $e = $this->assertThrows(
            DatabaseConnectionException::class,
            static fn (): mixed => new PdoConnectionFactory()->make($config, 'pool_name', $persistent),
        );

        $this->assertSame(DatabaseConnectionException::class, $e::class);
        $this->assertSame('pool_name', $e->connectionName);
        $this->assertSame(2002, $e->driverCode);
    }

    public function testTheReadTimeoutIsSetWhileConnectingAndPutBackAfterwards(): void
    {
        /** @var ArrayObject<string, mixed> $seen */
        $seen       = new ArrayObject();
        $connection = new Connection(new PDO('sqlite::memory:'), 'pool_name');
        $factory    = new PdoConnectionFactory(
            static function (string $dsn, ?string $username, ?string $password, array $options, string $name) use ($seen, $connection): Connection {
                $seen['ini']        = \ini_get('mysqlnd.net_read_timeout');
                $seen['dsn']        = $dsn;
                $seen['username']   = $username;
                $seen['password']   = $password;
                $seen['persistent'] = $options[PDO::ATTR_PERSISTENT] ?? null;
                $seen['name']       = $name;

                return $connection;
            },
        );

        $result = $factory->make(self::config(2), 'pool_name', true);

        $this->assertSame($connection, $result);
        $this->assertSame([
            'ini'        => '2',
            'dsn'        => 'mysql:host=127.0.0.1;port=3306;dbname=nope',
            'username'   => 'user',
            'password'   => 'pass',
            'persistent' => true,
            'name'       => 'pool_name',
        ], $seen->getArrayCopy());
        $this->assertSame('777', \ini_get(self::READ_TIMEOUT_INI));
    }

    public function testTheReadTimeoutIsLeftAloneWhenTheConfigDoesNotSetOne(): void
    {
        /** @var ArrayObject<string, mixed> $seen */
        $seen    = new ArrayObject();
        $factory = new PdoConnectionFactory(
            static function () use ($seen): Connection {
                $seen['ini'] = \ini_get('mysqlnd.net_read_timeout');

                return new Connection(new PDO('sqlite::memory:'), 'pool_name');
            },
        );

        $factory->make(self::config(null), 'pool_name', false);

        $this->assertSame('777', $seen['ini']);
        $this->assertSame('777', \ini_get(self::READ_TIMEOUT_INI));
    }

    public function testTheReadTimeoutIsPutBackWhenConnectingThrows(): void
    {
        /** @var ArrayObject<string, mixed> $seen */
        $seen    = new ArrayObject();
        $factory = new PdoConnectionFactory(
            static function () use ($seen): Connection {
                $seen['ini'] = \ini_get('mysqlnd.net_read_timeout');

                throw new RuntimeException('connect failed');
            },
        );

        $e = $this->assertThrows(
            RuntimeException::class,
            static fn (): mixed => $factory->make(self::config(5), 'pool_name', false),
        );

        $this->assertSame('connect failed', $e->getMessage());
        $this->assertSame('5', $seen['ini']);
        $this->assertSame('777', \ini_get(self::READ_TIMEOUT_INI));
    }

    public function testTheReadTimeoutIsPutBackWhenARealConnectFails(): void
    {
        $this->assertThrows(
            DatabaseConnectionException::class,
            static fn (): mixed => new PdoConnectionFactory()->make(self::config(5, 1), 'pool_name', false),
        );

        $this->assertSame('777', \ini_get(self::READ_TIMEOUT_INI));
    }
}
