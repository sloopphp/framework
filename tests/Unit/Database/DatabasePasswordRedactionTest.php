<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Database;

use Closure;
use Exception;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SensitiveParameterValue;
use Sloop\Config\Config;
use Sloop\Config\InvalidConfigException;
use Sloop\Database\Config\ConnectionConfigResolver;
use Sloop\Database\Config\SealedPasswords;
use Sloop\Database\Config\ValidatedConfig;
use Sloop\Database\Connection;
use Sloop\Database\ConnectionManager;
use Sloop\Database\Exception\DatabaseConfigException;
use Sloop\Database\Factory\ConnectionFactory;
use Sloop\Database\Replica\InMemoryDeadReplicaCache;
use Sloop\Database\Replica\RandomReplicaSelector;
use Sloop\Database\Replica\ReplicaSelectorRegistry;
use Sloop\Debug\Dumper;
use Sloop\Debug\Format;
use Sloop\Foundation\Application;
use Sloop\Foundation\Path;
use Sloop\Log\Log;
use Sloop\Support\Env;
use Sloop\Tests\Support\ThrowsAssertions;
use Sloop\Tests\Unit\Database\Stub\PasswordRecordingConnectionFactory;
use Sloop\Validation\ValidationMessages;
use Throwable;
use TypeError;

final class DatabasePasswordRedactionTest extends TestCase
{
    use ThrowsAssertions;

    private const string SECRET = 'SECRET-PASSWORD';

    private const array POOL = [
        'driver'   => 'mysql',
        'host'     => 'primary.internal',
        'database' => 'app',
        'username' => 'app_user',
        'password' => self::SECRET,
        'read'     => [
            ['host' => 'replica1.internal', 'password' => self::SECRET . '-replica'],
        ],
    ];

    private string $tmpDir;

    private string|false $ignoreArgs;

    private PasswordRecordingConnectionFactory $factory;

    protected function setUp(): void
    {
        // Without this, getTrace() carries no arguments and the trace assertions pass vacuously.
        $this->ignoreArgs = ini_set('zend.exception_ignore_args', '0');

        $this->tmpDir = sys_get_temp_dir() . '/sloop_db_password_test_' . bin2hex(random_bytes(8));
        mkdir($this->tmpDir);
        mkdir($this->tmpDir . '/config');
        mkdir($this->tmpDir . '/config/production');
        $this->factory = new PasswordRecordingConnectionFactory();
        $this->resetGlobals();
    }

    protected function tearDown(): void
    {
        ini_set('zend.exception_ignore_args', (string) $this->ignoreArgs);
        $this->resetGlobals();

        foreach (['database.php', 'database.connections.php', 'production/database.php'] as $file) {
            if (is_file($this->tmpDir . '/config/' . $file)) {
                unlink($this->tmpDir . '/config/' . $file);
            }
        }
        rmdir($this->tmpDir . '/config/production');
        rmdir($this->tmpDir . '/config');
        rmdir($this->tmpDir);
    }

    private function resetGlobals(): void
    {
        Path::reset();
        Config::reset();
        Env::reset();
        Log::reset();
        ValidationMessages::reset();
    }

    /**
     * @param array<array-key, mixed> $content
     */
    private function writeConfig(string $file, array $content): void
    {
        file_put_contents($this->tmpDir . '/config/' . $file, '<?php return ' . var_export($content, true) . ';');
    }

    /**
     * @param array<string, mixed> $pool
     */
    private function manager(array $pool = self::POOL): ConnectionManager
    {
        return new ConnectionManager(
            defaultName: 'main',
            configs: ['main' => $pool],
            factory: $this->factory,
            replicaSelectors: new ReplicaSelectorRegistry(['random' => new RandomReplicaSelector()]),
            deadCache: new InMemoryDeadReplicaCache(),
        );
    }

    private function dumped(object $value): string
    {
        ob_start();
        var_dump($value);

        return (string) ob_get_clean() . print_r($value, true) . Dumper::format([$value], Format::Text, 'here');
    }

    // The members a dumper reads with an array cast instead of __debugInfo(), as symfony/var-dumper does.
    private function holdsSecret(mixed $value, int $depth = 0): bool
    {
        if (\is_string($value)) {
            return str_contains($value, self::SECRET);
        }

        if ($depth > 12 || !(\is_array($value) || \is_object($value))) {
            return false;
        }

        foreach ((array) $value as $member) {
            if ($this->holdsSecret($member, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    private function assertHidesPassword(object $value): void
    {
        $dumped = $this->dumped($value);

        $this->assertStringNotContainsString(self::SECRET, $dumped);
        $this->assertFalse($this->holdsSecret($value));
        // Only the password is hidden: the rest is what the dump is for.
        $this->assertStringContainsString('primary.internal', $dumped);
        $this->assertStringContainsString('app_user', $dumped);
    }

    /**
     * @return list<string> Calls into Sloop, and from it into PHP, whose arguments hold the password
     */
    private function callsHoldingSecret(Throwable $e): array
    {
        $calls     = [];
        $inspected = 0;
        foreach ($e->getTrace() as $frame) {
            $class      = $frame['class'] ?? '';
            $intoSloop  = str_starts_with($class, 'Sloop\\') && !str_starts_with($class, 'Sloop\\Tests\\');
            $outOfSloop = $class === '' && str_starts_with($frame['file'] ?? '', \dirname(__DIR__, 3) . '/src/');
            if (!$intoSloop && !$outOfSloop) {
                continue;
            }

            foreach ($frame['args'] ?? [] as $argument) {
                $inspected++;
                if ($this->holdsSecret($argument)) {
                    $calls[] = $class . '::' . $frame['function'];
                }
            }
        }
        $this->assertGreaterThan(0, $inspected);

        return $calls;
    }

    public function testValidatedConfigHidesPasswordFromDumpsAndStillReturnsIt(): void
    {
        $config = ConnectionConfigResolver::validatePool('main', self::POOL)->primary;

        $this->assertHidesPassword($config);
        $this->assertSame(self::SECRET, $config->password);
    }

    public function testValidatedConfigDumpTellsAMissingPasswordFromAHiddenOne(): void
    {
        $hidden  = ConnectionConfigResolver::validatePool('main', self::POOL)->primary;
        $missing = ConnectionConfigResolver::validatePool('main', ['password' => null, 'read' => []] + self::POOL)->primary;

        $this->assertStringContainsString(SensitiveParameterValue::class, $this->dumped($hidden));
        $this->assertStringNotContainsString(SensitiveParameterValue::class, $this->dumped($missing));
        $this->assertNull($missing->password);
    }

    public function testValidatedConfigCannotBeSerialized(): void
    {
        $config = ConnectionConfigResolver::validatePool('main', self::POOL)->primary;

        $e = $this->assertThrows(Exception::class, static fn (): string => serialize($config));

        $this->assertSame("Serialization of 'SensitiveParameterValue' is not allowed", $e->getMessage());
    }

    public function testConnectionManagerHidesPasswordsBeforeAndAfterConnecting(): void
    {
        $manager = $this->manager();
        $this->assertHidesPassword($manager);

        $manager->connection(false);
        $manager->connection();

        $this->assertHidesPassword($manager);
        $this->assertSame([self::SECRET . '-replica', self::SECRET], $this->factory->passwords());
    }

    public function testConnectionManagerPassesAMissingAndAnEmptyPasswordThrough(): void
    {
        $pool = ['read' => []] + self::POOL;

        $this->manager(['password' => null] + $pool)->connection();
        $this->manager(['password' => ''] + $pool)->connection();
        $this->manager(array_diff_key($pool, ['password' => 0]))->connection();

        $this->assertSame([null, '', null], $this->factory->passwords());
    }

    public function testConnectionManagerOfAPersistentPoolHidesAnythingDerivedFromThePassword(): void
    {
        $manager = $this->manager(['persistent' => true] + self::POOL);

        $manager->connection(false);
        $manager->connection();

        $this->assertHidesPassword($manager);
        // A hash of the password lets whoever reads the dump check guesses.
        $this->assertDoesNotMatchRegularExpression('/[0-9a-f]{32}/i', $this->dumped($manager));
    }

    public function testPasswordsWrittenAsOneReferenceStayHiddenAndLeaveTheCallersConfigAlone(): void
    {
        $password = self::SECRET;
        $pool     = self::POOL;

        $pool['password']            = &$password;
        $pool['read'][0]['password'] = &$password;

        $manager = $this->manager($pool);
        $manager->connection(false);
        $manager->connection();

        $this->assertHidesPassword($manager);
        $this->assertSame([self::SECRET, self::SECRET], $this->factory->passwords());
        $this->assertSame(self::SECRET, $password);
    }

    // Kept above the configs that never end: with the limit on the depth broken, those take the process down before any assertion.
    public function testOptionsOfAReplicaStayReadableButNotTheArraysInThem(): void
    {
        $config = ['read' => [['options' => ['shown' => 'readable-option', 'nested' => ['hidden-option']]]]];
        $sealed = SealedPasswords::seal($config);

        $this->assertStringContainsString('readable-option', print_r($sealed, true));
        $this->assertStringNotContainsString('hidden-option', print_r($sealed, true));
        $this->assertSame($config, SealedPasswords::unseal($sealed));
    }

    /**
     * @return iterable<string, array{Closure(): array<mixed>}>
     */
    public static function endlessOptionsProvider(): iterable
    {
        yield 'holds itself' => [static function (): array {
            $options    = [];
            $options[1] = &$options;

            return $options;
        }];
        yield 'two hold each other' => [static function (): array {
            $one    = [1 => 'x'];
            $other  = [1 => 'y'];
            $one[2] = &$other;

            $other[2] = &$one;

            return $one;
        }];
        yield 'the same array over and over' => [static function (): array {
            $shared = ['password' => self::SECRET];
            for ($i = 0; $i < 30; $i++) {
                $shared = [$shared, $shared];
            }

            return $shared;
        }];
    }

    /**
     * @param Closure(): array<mixed> $options
     */
    #[DataProvider('endlessOptionsProvider')]
    public function testConfigWithEndlessOptionsStillConnects(Closure $options): void
    {
        // Built by a function, so that no variable is left that refers to the arrays.
        $sealed = SealedPasswords::seal(['options' => $options(), 'read' => []] + self::POOL);
        $this->assertStringNotContainsString(self::SECRET, print_r($sealed, true));

        $this->manager(SealedPasswords::unseal($sealed))->connection();

        $this->assertSame([self::SECRET], $this->factory->passwords());
    }

    public function testPoolThatContainsItselfHidesPasswords(): void
    {
        $pool           = self::POOL;
        $pool['parent'] = &$pool;

        $this->assertStringNotContainsString(self::SECRET, print_r(SealedPasswords::seal($pool), true));
    }

    public function testPasswordsAreHiddenAtAnyDepthAndComeBackAsWritten(): void
    {
        $config = ['password' => 'top-secret', 'read' => ['tokyo' => [['host' => 'replica', 'password' => 'inner-secret', 'options' => ['more' => ['password' => 'deep-secret']]]]]];
        $sealed = SealedPasswords::seal($config);

        $this->assertStringNotContainsString('-secret', print_r($sealed, true));
        $this->assertStringContainsString('replica', print_r($sealed, true));
        $this->assertSame($config, SealedPasswords::unseal($sealed));
    }

    public function testMissingPasswordIsToldFromAHiddenOne(): void
    {
        $this->assertSame(['password' => null], SealedPasswords::seal(['password' => null]));
    }

    public function testValuesThatAreAlreadyWrappedComeBackWrapped(): void
    {
        $config = ['password' => new SensitiveParameterValue('a'), 'host' => new SensitiveParameterValue('b')];

        $this->assertSame($config, SealedPasswords::unseal(SealedPasswords::seal($config)));
    }

    public function testPasswordsAreWrappedInEveryPlaceTheSameReferenceIsUsed(): void
    {
        $replica = ['password' => self::SECRET];
        $sealed  = SealedPasswords::seal(['read' => [&$replica, &$replica]]);

        $this->assertStringNotContainsString(self::SECRET, print_r($sealed, true));
        $this->assertSame(['password' => self::SECRET], $replica);
    }

    #[DataProvider('configThatIsNotAnArrayProvider')]
    public function testConfigThatIsNotAnArrayIsRejectedWithoutShowingIt(?string $config): void
    {
        $arguments = [
            'main',
            ['main' => ['read' => []] + self::POOL, 'old' => $config],
            $this->factory,
            new ReplicaSelectorRegistry(['random' => new RandomReplicaSelector()]),
            new InMemoryDeadReplicaCache(),
        ];

        $e = $this->assertThrows(
            TypeError::class,
            static fn (): ConnectionManager => new ReflectionClass(ConnectionManager::class)->newInstance(...$arguments),
        );

        $this->assertStringContainsString('ConnectionConfigResolver::validatePool()', $e->getMessage());
        $this->assertStringNotContainsString(self::SECRET, $e->getMessage());
        $this->assertSame([], $this->callsHoldingSecret($e));
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function configThatIsNotAnArrayProvider(): iterable
    {
        yield 'nothing' => [null];
        yield 'a URL' => ['mysql://app:' . self::SECRET . '@db.internal/app'];
    }

    public function testApplicationHidesPasswords(): void
    {
        $this->writeConfig('database.php', ['default' => 'main', 'connections' => ['main' => self::POOL]]);

        $app = new Application($this->tmpDir);

        $this->assertHidesPassword($app);
    }

    public function testApplicationHandsTheConfiguredPasswordToTheConnection(): void
    {
        $this->writeConfig('database.php', ['default' => 'main', 'connections' => ['main' => ['read' => []] + self::POOL]]);
        $app = new Application($this->tmpDir);
        $app->container->singleton(ConnectionFactory::class, fn (): ConnectionFactory => $this->factory);
        $manager = $app->container->get(ConnectionManager::class);
        $this->assertInstanceOf(ConnectionManager::class, $manager);

        $manager->connection();

        $this->assertSame([self::SECRET], $this->factory->passwords());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function rejectedPoolProvider(): iterable
    {
        yield 'password that is not a string' => [
            ['password' => [self::SECRET]], 'password',
        ];
        yield 'password already wrapped' => [
            ['password' => new SensitiveParameterValue(self::SECRET)], 'password',
        ];
        yield 'mistyped password key' => [
            ['pass_word' => self::SECRET], 'pass_word',
        ];
        yield 'host that is null' => [
            ['host' => null], 'host',
        ];
        yield 'driver that is not supported' => [
            ['driver' => 'pgsql'], 'pgsql',
        ];
        yield 'host unsafe in a DSN' => [
            ['host' => 'a;b'], 'host',
        ];
        yield 'port' => [
            ['port' => '3306'], 'port',
        ];
        yield 'charset' => [
            ['charset' => 'no such charset'], 'charset',
        ];
        yield 'collation' => [
            ['collation' => 'a b'], 'collation',
        ];
        yield 'prefix' => [
            ['prefix' => 1], 'prefix',
        ];
        yield 'casts' => [
            ['casts' => 1], 'casts',
        ];
        yield 'options' => [
            ['options' => 1], 'options',
        ];
        yield 'health_check' => [
            ['health_check' => 1], 'health_check',
        ];
        yield 'replica_selector' => [
            ['replica_selector' => 1], 'replica_selector',
        ];
        yield 'log_bindings' => [
            ['log_bindings' => 1], 'log_bindings',
        ];
        yield 'dead_cache_ttl_seconds' => [
            ['dead_cache_ttl_seconds' => 0], 'dead_cache_ttl_seconds',
        ];
        yield 'read that is not a list' => [
            ['read' => 1], 'read',
        ];
        yield 'read that is a URL' => [
            ['read' => 'mysql://app:' . self::SECRET . '@replica1.internal/app'], 'read',
        ];
        yield 'replica that is a URL' => [
            ['read' => [['host' => 'replica1.internal'], 'mysql://app:' . self::SECRET . '@replica2.internal/app']], 'read[1]',
        ];
        yield 'replica that is not in a list' => [
            ['read' => ['password' => self::SECRET]], 'password',
        ];
        yield 'mistyped key in a replica' => [
            ['read' => [['hots' => 'replica1.internal']]], 'hots',
        ];
        yield 'read timeout shorter than the query timeout' => [
            ['read_timeout_seconds' => 1, 'query_timeout_ms' => 5000], 'read_timeout_seconds',
        ];
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('rejectedPoolProvider')]
    public function testRejectedPoolKeepsPasswordOutOfTheException(array $change, string $named): void
    {
        $e = $this->assertThrows(
            DatabaseConfigException::class,
            fn (): ConnectionManager => $this->manager($change + self::POOL),
        );

        $this->assertSame([], $this->callsHoldingSecret($e));
        $this->assertStringContainsString($named, $e->getMessage());
        $this->assertStringNotContainsString(self::SECRET, $e->getMessage());
    }

    // ValidatedConfig gives the password to whoever reads the property, as json_encode() does.
    public function testReadTimeoutErrorLeavesNoValidatedConfigInTheTrace(): void
    {
        $e = $this->assertThrows(
            DatabaseConfigException::class,
            fn (): ConnectionManager => $this->manager(['read_timeout_seconds' => 1, 'query_timeout_ms' => 5000] + self::POOL),
        );

        $arguments = [];
        foreach ($e->getTrace() as $frame) {
            if (($frame['class'] ?? '') === ConnectionConfigResolver::class) {
                $arguments[] = $frame['args'] ?? [];
            }
        }
        $json = (string) json_encode($arguments);

        $this->assertStringContainsString('5000', $json);
        $this->assertStringNotContainsString(self::SECRET, $json);
    }

    public function testPoolWithoutARequiredKeyKeepsPasswordOutOfTheTraceArguments(): void
    {
        $e = $this->assertThrows(
            DatabaseConfigException::class,
            fn (): ConnectionManager => $this->manager(array_diff_key(self::POOL, ['host' => 0])),
        );

        $this->assertSame([], $this->callsHoldingSecret($e));
    }

    public function testSingleConnectionWithAMistypedKeyKeepsPasswordOutOfTheTraceArguments(): void
    {
        $config = ['hots' => 'a'] + array_diff_key(self::POOL, ['read' => 0]);

        $e = $this->assertThrows(
            DatabaseConfigException::class,
            static fn (): ValidatedConfig => ConnectionConfigResolver::validate('main', $config),
        );

        $this->assertSame([], $this->callsHoldingSecret($e));
    }

    public function testApplicationKeepsPasswordOutOfTheTraceOfARejectedConnection(): void
    {
        $this->writeConfig('database.php', ['default' => 'main', 'connections' => ['main' => ['port' => '3306'] + self::POOL]]);

        $e = $this->assertThrows(DatabaseConfigException::class, fn (): Application => new Application($this->tmpDir));

        $this->assertSame([], $this->callsHoldingSecret($e));
    }

    public function testApplicationKeepsPasswordOutOfTheTraceOfAnUndefinedDefault(): void
    {
        $this->writeConfig('database.php', ['default' => 'other', 'connections' => ['main' => self::POOL]]);

        $e = $this->assertThrows(DatabaseConfigException::class, fn (): Application => new Application($this->tmpDir));

        $this->assertSame([], $this->callsHoldingSecret($e));
    }

    /**
     * @return iterable<string, array{array<string, array<array-key, mixed>>, string}>
     */
    public static function clashingFilesProvider(): iterable
    {
        yield 'the same key in two files' => [
            [
                'database.php'             => ['connections' => ['password' => self::SECRET]],
                'database.connections.php' => ['password' => self::SECRET],
            ],
            'database.connections.password',
        ];
        yield 'a list and an array with string keys' => [
            [
                'database.php'             => ['connections' => [self::SECRET]],
                'database.connections.php' => ['password' => self::SECRET],
            ],
            'database.connections',
        ];
        yield 'an environment file of another shape' => [
            [
                'database.php'            => ['connections' => ['password' => self::SECRET]],
                'production/database.php' => ['connections' => [self::SECRET]],
            ],
            'database.connections',
        ];
    }

    /**
     * @param array<string, array<array-key, mixed>> $files
     */
    #[DataProvider('clashingFilesProvider')]
    public function testClashingConfigFilesKeepValuesOutOfTheTraceArguments(array $files, string $key): void
    {
        foreach ($files as $file => $content) {
            $this->writeConfig($file, $content);
        }

        $e = $this->assertThrows(
            InvalidConfigException::class,
            fn () => Config::load($this->tmpDir . '/config', 'production'),
        );

        $this->assertSame([], $this->callsHoldingSecret($e));
        $this->assertStringContainsString($key, $e->getMessage());
    }

    public function testWithConfigKeepsOverridesOutOfTheTraceArguments(): void
    {
        $e = $this->assertThrows(LogicException::class, static fn (): mixed => Config::withConfig(
            ['database.connections.main.password' => self::SECRET],
            static fn (): never => throw new LogicException('thrown by the callback'),
        ));

        $this->assertSame([], $this->callsHoldingSecret($e));
    }

    public function testFailureToConnectKeepsPasswordOutOfTheTraceArguments(): void
    {
        $manager = new ConnectionManager(
            defaultName: 'main',
            configs: ['main' => ['read' => []] + self::POOL],
            factory: new class () implements ConnectionFactory {
                public function make(ValidatedConfig $config, string $name, bool $persistent): Connection
                {
                    throw new LogicException('refused');
                }
            },
            replicaSelectors: new ReplicaSelectorRegistry(['random' => new RandomReplicaSelector()]),
            deadCache: new InMemoryDeadReplicaCache(),
        );

        $e = $this->assertThrows(LogicException::class, static fn (): Connection => $manager->connection());

        $this->assertSame([], $this->callsHoldingSecret($e));
    }
}
