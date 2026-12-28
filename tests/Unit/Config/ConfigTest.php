<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Config;

use ArrayObject;
use Closure;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SensitiveParameterValue;
use Sloop\Config\Config;
use Sloop\Config\InvalidConfigException;
use Sloop\Tests\Support\ThrowsAssertions;

final class ConfigTest extends TestCase
{
    use ThrowsAssertions;

    private string $fixturesPath;

    protected function setUp(): void
    {
        Config::reset();
        $this->fixturesPath = __DIR__ . '/fixtures';
    }

    protected function tearDown(): void
    {
        Config::reset();
    }

    // ---------------------------------------------------------------
    // load
    // ---------------------------------------------------------------

    public function testLoadReadsPhpFilesFromDirectory(): void
    {
        Config::load($this->fixturesPath);

        $this->assertSame('Sloop', Config::get('app.name'));
        $this->assertSame('localhost', Config::get('database.host'));
        $this->assertSame(3306, Config::get('database.port'));
    }

    public function testLoadMergesEnvironmentOverrides(): void
    {
        Config::load($this->fixturesPath, 'production');

        $this->assertSame('localhost', Config::get('database.host'));
        $this->assertSame(3306, Config::get('database.port'));
        $this->assertTrue(Config::get('database.pooling'));
    }

    public function testLoadIgnoresNonexistentEnvironmentDirectory(): void
    {
        Config::load($this->fixturesPath, 'nonexistent');

        $this->assertSame('Sloop', Config::get('app.name'));
    }

    public function testLoadThrowsForEnvironmentNameWithPathTraversal(): void
    {
        // The environment name becomes a path segment whose PHP files get
        // executed, so a tainted APP_ENV must not escape the config directory.
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessageIsOrContains('Invalid environment name: ../evil (only [A-Za-z0-9_-] is allowed)');

        Config::load($this->fixturesPath, '../evil');
    }

    public function testLoadThrowsForEnvironmentNameWithDirectorySeparator(): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessageIsOrContains('Invalid environment name: sub/dir (only [A-Za-z0-9_-] is allowed)');

        Config::load($this->fixturesPath, 'sub/dir');
    }

    public function testLoadThrowsForNonexistentDirectory(): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessageIsOrContains('Config directory does not exist: /nonexistent/path');

        Config::load('/nonexistent/path');
    }

    public function testLoadThrowsWhenCalledTwice(): void
    {
        Config::load($this->fixturesPath);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('Configuration has already been loaded');

        Config::load($this->fixturesPath);
    }

    public function testLoadThrowsForNonArrayConfigFile(): void
    {
        $invalidPath = $this->fixturesPath . '/invalid';

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessageIsOrContains(
            'Config file must return an array, got string: ' . $invalidPath . DIRECTORY_SEPARATOR . 'broken.php'
        );

        Config::load($invalidPath);
    }

    // ---------------------------------------------------------------
    // get
    // ---------------------------------------------------------------

    public function testGetReturnsDotNotatedValue(): void
    {
        Config::load($this->fixturesPath);

        $this->assertSame('Sloop', Config::get('app.name'));
        $this->assertFalse(Config::get('app.debug'));
        $this->assertSame('UTC', Config::get('app.timezone'));
    }

    public function testGetReturnsTopLevelArray(): void
    {
        Config::load($this->fixturesPath);

        $app = Config::get('app');

        $this->assertIsArray($app);
        $this->assertSame('Sloop', $app['name']);
    }

    public function testGetReturnsDefaultForMissingKey(): void
    {
        Config::load($this->fixturesPath);

        $this->assertNull(Config::get('nonexistent'));
        $this->assertSame('fallback', Config::get('nonexistent', 'fallback'));
        $this->assertSame('default', Config::get('app.missing', 'default'));
    }

    public function testGetReturnsNullBeforeLoad(): void
    {
        $this->assertNull(Config::get('app.name'));
    }

    // ---------------------------------------------------------------
    // getString / getInt / getFloat / getBool
    // ---------------------------------------------------------------

    public function testGetStringReturnsStringValue(): void
    {
        Config::load($this->fixturesPath);

        $this->assertSame('localhost', Config::getString('database.host'));
    }

    public function testGetStringReturnsDefaultForMissingKey(): void
    {
        Config::load($this->fixturesPath);

        $this->assertSame('', Config::getString('database.missing'));
        $this->assertSame('fallback', Config::getString('database.missing', 'fallback'));
    }

    /**
     * @return array<string, array{Closure(): mixed, string}>
     */
    public static function wrongTypeProvider(): array
    {
        return [
            'getString() on an int'         => [static fn (): mixed => Config::getString('database.port', 'fallback'), 'Config database.port must be a string, int given.'],
            'getInt() on a numeric string'  => [static fn (): mixed => Config::getInt('database.port_as_string', 5432), 'Config database.port_as_string must be an int, string given.'],
            'getInt() on a float'           => [static fn (): mixed => Config::getInt('database.timeout'), 'Config database.timeout must be an int, float given.'],
            'getFloat() on a string'        => [static fn (): mixed => Config::getFloat('database.host'), 'Config database.host must be a float or an int, string given.'],
            'getBool() on an int'           => [static fn (): mixed => Config::getBool('database.port', true), 'Config database.port must be a bool, int given.'],
            'getString() on an array'       => [static fn (): mixed => Config::getString('database'), 'Config database must be a string, array given.'],
        ];
    }

    /**
     * @param Closure(): mixed $read
     */
    #[DataProvider('wrongTypeProvider')]
    public function testTypedAccessorThrowsWhenTheValueHasAnotherType(Closure $read, string $message): void
    {
        Config::load($this->fixturesPath);

        $e = $this->assertThrows(InvalidConfigException::class, $read);

        $this->assertSame(InvalidConfigException::class, $e::class);
        $this->assertSame($message, $e->getMessage());
    }

    public function testTypedAccessorReturnsTheDefaultWhenTheValueIsNull(): void
    {
        Config::load($this->fixturesPath);

        Config::withConfig(['database.unset' => null], function (): void {
            $this->assertSame('fallback', Config::getString('database.unset', 'fallback'));
            $this->assertSame(7, Config::getInt('database.unset', 7));
            $this->assertSame(1.5, Config::getFloat('database.unset', 1.5));
            $this->assertTrue(Config::getBool('database.unset', true));
        });
    }

    /**
     * @return array<string, array{Closure(): mixed}>
     */
    public static function readThroughScalarProvider(): array
    {
        return [
            'get()'       => [static fn (): mixed => Config::get('database.host.port', 3306)],
            'getString()' => [static fn (): mixed => Config::getString('database.host.port', 'fallback')],
            'getInt()'    => [static fn (): mixed => Config::getInt('database.host.port', 3306)],
            'getFloat()'  => [static fn (): mixed => Config::getFloat('database.host.port', 1.5)],
            'getBool()'   => [static fn (): mixed => Config::getBool('database.host.port', true)],
        ];
    }

    /**
     * @param Closure(): mixed $read
     */
    #[DataProvider('readThroughScalarProvider')]
    public function testReadingAKeyUnderAScalarThrows(Closure $read): void
    {
        Config::load($this->fixturesPath);

        $e = $this->assertThrows(InvalidConfigException::class, $read);

        $this->assertSame(InvalidConfigException::class, $e::class);
        $this->assertSame('Config database.host must be an array to read a key under it, string given.', $e->getMessage());
    }

    public function testReadingAKeyUnderAScalarNamesOnlyTheScalarInTheMessage(): void
    {
        Config::load($this->fixturesPath);

        $e = $this->assertThrows(
            InvalidConfigException::class,
            static fn (): mixed => Config::get('database.host.typed.by.a.visitor'),
        );

        $this->assertSame('Config database.host must be an array to read a key under it, string given.', $e->getMessage());
    }

    public function testReadingAKeyUnderAnObjectOrABoolThrows(): void
    {
        Config::load($this->fixturesPath);

        Config::withConfig(['app.mailer' => new ArrayObject(['host' => 'smtp'])], function (): void {
            $e = $this->assertThrows(InvalidConfigException::class, static fn (): mixed => Config::get('app.mailer.host'));
            $this->assertSame('Config app.mailer must be an array to read a key under it, ArrayObject given.', $e->getMessage());
        });

        $e = $this->assertThrows(InvalidConfigException::class, static fn (): mixed => Config::getString('database.pooling.mode'));
        $this->assertSame('Config database.pooling must be an array to read a key under it, bool given.', $e->getMessage());
    }

    public function testReadingAKeyUnderNullReturnsTheDefault(): void
    {
        Config::load($this->fixturesPath);

        Config::withConfig(['database.unset' => null], function (): void {
            $this->assertSame('fallback', Config::get('database.unset.port', 'fallback'));
            $this->assertSame('fallback', Config::getString('database.unset.port', 'fallback'));
            $this->assertSame(7, Config::getInt('database.unset.port', 7));
            $this->assertSame(1.5, Config::getFloat('database.unset.port', 1.5));
            $this->assertTrue(Config::getBool('database.unset.port', true));
        });
    }

    public function testReadingAKeyUnderAnEnvironmentOverrideThatIsNullReturnsTheDefault(): void
    {
        Config::load(__DIR__ . '/fixtures-intermediate', 'production');

        $this->assertSame('fallback', Config::getString('security.csrf.origin', 'fallback'));
        $this->assertFalse(Config::has('security.csrf.origin'));
    }

    // ---------------------------------------------------------------
    // dotted file names
    // ---------------------------------------------------------------

    public function testADottedFileNameIsNestedUnderTheKeysItNames(): void
    {
        // glob() returns app.mail.php before app.php; the result must not
        // depend on that order.
        Config::load(__DIR__ . '/fixtures-dotted/nested');

        $this->assertSame(
            ['host' => 'smtp.example.com', 'from' => 'noreply@example.com', 'queue' => ['name' => 'mail']],
            Config::get('app.mail'),
        );
        $this->assertSame('Sloop', Config::get('app.name'));
        $this->assertSame('file', Config::get('cache.store.driver'));
        $this->assertSame(['app', 'cache'], array_keys(Config::all()));
    }

    public function testWithConfigOverridesAValueFromADottedFileName(): void
    {
        Config::load(__DIR__ . '/fixtures-dotted/nested');

        Config::withConfig(['app.mail' => ['from' => 'test@example.com']], function (): void {
            $this->assertSame(['from' => 'test@example.com'], Config::get('app.mail'));
        });
        Config::withConfig(['app.mail.from' => 'test@example.com'], function (): void {
            $this->assertSame('test@example.com', Config::getString('app.mail.from'));
            $this->assertSame('smtp.example.com', Config::getString('app.mail.host'));
        });
    }

    public function testAnEnvironmentOverrideInADottedFileNameMergesIntoTheBase(): void
    {
        Config::load(__DIR__ . '/fixtures-dotted/nested', 'production');

        $this->assertSame('ops@example.com', Config::get('app.mail.from'));
        $this->assertSame('smtp.example.com', Config::get('app.mail.host'));
    }

    public function testDottedFileNamesMergeNestedArraysAndTreatNullAsNotWritten(): void
    {
        Config::load(__DIR__ . '/fixtures-dotted/deep-merge');

        $this->assertSame(
            ['from' => 'app@example.com', 'options' => ['tls' => true, 'port' => 587]],
            Config::get('app.mail'),
        );
    }

    public function testAnEmptyArrayInOneFileTakesTheValueOfAnother(): void
    {
        Config::load(__DIR__ . '/fixtures-dotted/empty-array');

        $this->assertSame(['admin' => 'b@example.com'], Config::get('app.mail.to'));
    }

    public function testAnEmptyArrayInALaterFileKeepsTheValueOfAnother(): void
    {
        // app.mail.php writes [] over a map, a list and a scalar; app.cache.php
        // returns [] under a scalar; app.queue.php returns [] where nothing is.
        Config::load(__DIR__ . '/fixtures-dotted/empty-later');

        $this->assertSame(
            ['to' => ['admin' => 'a@example.com'], 'cc' => ['b@example.com'], 'host' => 'smtp.example.com'],
            Config::get('app.mail'),
        );
        $this->assertSame('file', Config::get('app.cache'));
        $this->assertSame([], Config::get('app.queue'));
    }

    public function testADottedFileNameFillsAKeyThatIsNull(): void
    {
        Config::load(__DIR__ . '/fixtures-dotted/null-prefix');

        $this->assertSame(['from' => 'mail@example.com'], Config::get('app.mail'));
    }

    /**
     * @return array<string, array{string, string|null, string}>
     */
    public static function dottedFileNameErrorProvider(): array
    {
        $dir = __DIR__ . '/fixtures-dotted';
        $sep = DIRECTORY_SEPARATOR;

        return [
            'the same key in two files'            => ['leaf-conflict', null, 'Config app.mail.from is written in two files; ' . $dir . '/leaf-conflict' . $sep . 'app.mail.php writes it again.'],
            'the same key in two environment files' => ['env-conflict', 'production', 'Config app.mail.from is written in two files; ' . $dir . '/env-conflict' . $sep . 'production' . $sep . 'app.mail.php writes it again.'],
            'a key under a scalar'                 => ['scalar-prefix', null, 'Config app.mail is not an array, so ' . $dir . '/scalar-prefix' . $sep . 'app.mail.php cannot add keys under it.'],
            'an empty segment'                     => ['empty-segment', null, 'Config file name must be dot-separated names that are not empty, only digits or an integer: ' . $dir . '/empty-segment' . $sep . 'mail..php'],
            'a segment of only digits'             => ['numeric-segment', null, 'Config file name must be dot-separated names that are not empty, only digits or an integer: ' . $dir . '/numeric-segment' . $sep . 'app.0.php'],
            'a name of only digits'                => ['numeric-top', null, 'Config file name must be dot-separated names that are not empty, only digits or an integer: ' . $dir . '/numeric-top' . $sep . '0.php'],
            'a segment PHP makes an integer key'   => ['negative-segment', null, 'Config file name must be dot-separated names that are not empty, only digits or an integer: ' . $dir . '/negative-segment' . $sep . 'app.-1.php'],
            'the same key deeper down'             => ['deep-conflict', null, 'Config app.mail.opts.port is written in two files; ' . $dir . '/deep-conflict' . $sep . 'app.mail.php writes it again.'],
            'an array and a scalar under one key'  => ['array-and-scalar', null, 'Config app.mail.opts is written in two files; ' . $dir . '/array-and-scalar' . $sep . 'app.mail.php writes it again.'],
            'two lists under one key'              => ['two-lists', null, 'Config app.mail.to is written in two files; ' . $dir . '/two-lists' . $sep . 'app.mail.php writes it again.'],
            'a list and a map under one key'       => ['list-and-map', null, 'Config app.mail.to is a list in one file and an array with string keys in another; ' . $dir . '/list-and-map' . $sep . 'app.mail.php writes the other shape.'],
            'a file under a list'                  => ['under-a-list', null, 'Config hosts is a list, so ' . $dir . '/under-a-list' . $sep . 'hosts.extra.php cannot add keys under it.'],
        ];
    }

    #[DataProvider('dottedFileNameErrorProvider')]
    public function testLoadThrowsForADottedFileNameThatCannotBeNested(string $fixture, ?string $environment, string $message): void
    {
        $e = $this->assertThrows(
            InvalidConfigException::class,
            static function () use ($fixture, $environment): void {
                Config::load(__DIR__ . '/fixtures-dotted/' . $fixture, $environment);
            },
        );

        $this->assertSame(InvalidConfigException::class, $e::class);
        $this->assertSame($message, $e->getMessage());
    }

    public function testGetIntReturnsIntValue(): void
    {
        Config::load($this->fixturesPath);

        $this->assertSame(3306, Config::getInt('database.port'));
    }

    public function testGetIntReturnsDefaultForMissingKey(): void
    {
        Config::load($this->fixturesPath);

        $this->assertSame(0, Config::getInt('database.missing'));
        $this->assertSame(5432, Config::getInt('database.missing', 5432));
    }

    public function testGetFloatReturnsFloatValue(): void
    {
        Config::load($this->fixturesPath);

        $this->assertSame(2.5, Config::getFloat('database.timeout'));
    }

    public function testGetFloatPromotesIntValue(): void
    {
        Config::load($this->fixturesPath);

        $this->assertSame(3306.0, Config::getFloat('database.port'));
    }

    public function testGetFloatReturnsDefaultForMissingKey(): void
    {
        Config::load($this->fixturesPath);

        $this->assertSame(0.0, Config::getFloat('database.missing'));
        $this->assertSame(1.5, Config::getFloat('database.missing', 1.5));
    }

    public function testGetBoolReturnsBoolValue(): void
    {
        Config::load($this->fixturesPath);

        // Pass a default that differs from the declared value so the test
        // fails if the default is returned instead of the configured one.
        $this->assertFalse(Config::getBool('database.pooling', true));
    }

    public function testGetBoolReturnsDefaultForMissingKey(): void
    {
        Config::load($this->fixturesPath);

        $this->assertFalse(Config::getBool('database.missing'));
        $this->assertTrue(Config::getBool('database.missing', true));
    }

    public function testAValueOfTheWrongTypeStaysOutOfTheTrace(): void
    {
        Config::load($this->fixturesPath);

        // Without this, getTrace() carries no arguments and the assertion on them passes vacuously.
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');

        try {
            $e = $this->assertThrows(
                InvalidConfigException::class,
                static fn () => Config::getInt('database.host'),
            );
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
        }

        $arguments = $e->getTrace()[0]['args'] ?? [];

        $this->assertSame('database.host', $arguments[0] ?? null);
        $this->assertInstanceOf(SensitiveParameterValue::class, $arguments[2] ?? null);
    }

    // ---------------------------------------------------------------
    // has
    // ---------------------------------------------------------------

    public function testHasReturnsTrueForExistingKey(): void
    {
        Config::load($this->fixturesPath);

        $this->assertTrue(Config::has('app'));
        $this->assertTrue(Config::has('app.name'));
        $this->assertTrue(Config::has('database.port'));
    }

    public function testHasReturnsFalseForMissingKey(): void
    {
        Config::load($this->fixturesPath);

        $this->assertFalse(Config::has('nonexistent'));
        $this->assertFalse(Config::has('app.missing'));
    }

    public function testHasReturnsFalseForAKeyUnderAScalarOrNull(): void
    {
        Config::load($this->fixturesPath);

        $this->assertFalse(Config::has('database.host.port'));
        $this->assertFalse(Config::has('database.pooling.mode'));

        Config::withConfig(['database.unset' => null], function (): void {
            $this->assertTrue(Config::has('database.unset'));
            $this->assertFalse(Config::has('database.unset.port'));
        });
    }

    // ---------------------------------------------------------------
    // all
    // ---------------------------------------------------------------

    public function testAllReturnsEntireConfiguration(): void
    {
        Config::load($this->fixturesPath);

        $all = Config::all();

        $this->assertArrayHasKey('app', $all);
        $this->assertArrayHasKey('database', $all);
        $this->assertSame('Sloop', Config::get('app.name'));
    }

    public function testAllReturnsEmptyBeforeLoad(): void
    {
        $this->assertSame([], Config::all());
    }

    // ---------------------------------------------------------------
    // isLoaded
    // ---------------------------------------------------------------

    public function testIsLoadedReturnsFalseBeforeLoad(): void
    {
        $this->assertFalse(Config::isLoaded());
    }

    public function testIsLoadedReturnsTrueAfterLoad(): void
    {
        Config::load($this->fixturesPath);

        $this->assertTrue(Config::isLoaded());
    }

    // ---------------------------------------------------------------
    // withConfig
    // ---------------------------------------------------------------

    public function testWithConfigOverridesValues(): void
    {
        Config::load($this->fixturesPath);

        Config::withConfig(['app.name' => 'TestApp'], function () {
            $this->assertSame('TestApp', Config::get('app.name'));
        });

        $this->assertSame('Sloop', Config::get('app.name'));
    }

    public function testWithConfigOverridesMultipleValues(): void
    {
        Config::load($this->fixturesPath);

        Config::withConfig([
            'app.name' => 'Override',
            'database.host' => 'test-db',
        ], function () {
            $this->assertSame('Override', Config::get('app.name'));
            $this->assertSame('test-db', Config::get('database.host'));
        });

        $this->assertSame('Sloop', Config::get('app.name'));
        $this->assertSame('localhost', Config::get('database.host'));
    }

    public function testWithConfigRestoresOnException(): void
    {
        Config::load($this->fixturesPath);

        $thrown = $this->assertThrows(
            RuntimeException::class,
            static fn (): mixed => Config::withConfig(['app.name' => 'Temp'], static function (): never {
                throw new RuntimeException('error');
            }),
        );

        $this->assertSame('error', $thrown->getMessage());
        $this->assertSame('Sloop', Config::get('app.name'));
    }

    public function testWithConfigRestoresOnError(): void
    {
        Config::load($this->fixturesPath);

        $thrown = $this->assertThrows(
            \Error::class,
            static fn (): mixed => Config::withConfig(['app.name' => 'Temp'], static function (): never {
                throw new \Error('fatal');
            }),
        );

        $this->assertSame('fatal', $thrown->getMessage());
        $this->assertSame('Sloop', Config::get('app.name'));
    }

    public function testWithConfigReturnsCallbackResult(): void
    {
        Config::load($this->fixturesPath);

        $result = Config::withConfig(['app.name' => 'Test'], fn () => Config::get('app.name'));

        $this->assertSame('Test', $result);
    }

    public function testWithConfigSupportsNestedCalls(): void
    {
        Config::load($this->fixturesPath);

        Config::withConfig(['app.name' => 'Level1'], function () {
            $this->assertSame('Level1', Config::get('app.name'));

            Config::withConfig(['app.name' => 'Level2'], function () {
                $this->assertSame('Level2', Config::get('app.name'));
            });

            $this->assertSame('Level1', Config::get('app.name'));
        });

        $this->assertSame('Sloop', Config::get('app.name'));
    }

    // ---------------------------------------------------------------
    // Environment override merging
    // ---------------------------------------------------------------

    public function testEnvironmentOverrideReplacesANestedListInsteadOfAppendingToIt(): void
    {
        Config::load($this->fixturesPath, 'production');

        $this->assertSame([['host' => 'replica-1'], ['host' => 'replica-2']], Config::get('lists.connections.main.read'));
        $this->assertSame('db', Config::get('lists.connections.main.host'));
    }

    public function testEnvironmentOverrideWithAnEmptyListEmptiesAList(): void
    {
        Config::load($this->fixturesPath, 'production');

        $this->assertSame([], Config::get('lists.emptied'));
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function listOverrideProvider(): array
    {
        return [
            'a list replacing an empty list'          => ['lists.empty_to_list', ['x']],
            'a list replacing a scalar'               => ['lists.scalar_to_list', ['x']],
            'a list missing from the base'            => ['lists.new_list', ['x', 'y']],
            'a list the environment does not mention' => ['lists.untouched', ['a', 'b']],
            'an associative array over a scalar'      => ['lists.scalar_to_assoc', ['key' => 'value']],
            'a scalar over an associative array'      => ['lists.assoc_to_scalar', 'single'],
            'a list with gaps replacing a list'       => ['lists.gapped', [1 => 'prod']],
            'an integer-keyed map replacing one'      => ['lists.int_map', [2 => 10]],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function mismatchedShapeProvider(): array
    {
        $listOverAssoc = ' is a list but the base value is an array with string keys; write the same shape as the base.';
        $assocOverList = ' is an array with string keys but the base value is a list; write the same shape as the base.';

        return [
            'an empty array over an associative array' => ['empty_over_assoc', 'Config "s.headers" in environment "production"' . $listOverAssoc],
            'a list over an associative array'         => ['list_over_assoc', 'Config "s.headers" in environment "production"' . $listOverAssoc],
            'an associative array over a list'         => ['assoc_over_list', 'Config "s.origins" in environment "production"' . $assocOverList],
            'string and integer keys over a list'      => ['mixed_keys_over_list', 'Config "s.items" in environment "production"' . $assocOverList],
            'a list over an associative array, nested' => ['nested_list_over_assoc', 'Config "s.pool.main.options" in environment "production"' . $listOverAssoc],
        ];
    }

    #[DataProvider('mismatchedShapeProvider')]
    public function testEnvironmentOverrideWhoseShapeDiffersFromTheBaseThrows(string $fixture, string $message): void
    {
        $thrown = $this->assertThrows(
            InvalidConfigException::class,
            static fn () => Config::load(__DIR__ . '/fixtures-shape/' . $fixture, 'production'),
        );

        $this->assertSame($message, $thrown->getMessage());
    }

    public function testEnvironmentOverrideWithAnAssociativeArrayFillsAnEmptyArray(): void
    {
        Config::load(__DIR__ . '/fixtures-shape/assoc_over_empty', 'production');

        $this->assertSame(['X-Frame-Options' => 'DENY'], Config::get('s.headers'));
    }

    public function testEnvironmentOverrideIntoAnEmptyArrayKeepsItsIntegerKeys(): void
    {
        Config::load(__DIR__ . '/fixtures-shape/int_keyed_assoc_over_empty', 'production');

        $this->assertSame(['key' => 'value', 5 => 'x'], Config::get('s.items'));
    }

    public function testEnvironmentOverrideAppendsIntegerKeysInsideAnAssociativeArray(): void
    {
        Config::load(__DIR__ . '/fixtures-shape/int_keys_inside_assoc', 'production');

        $this->assertSame(['key' => 'value', 'other' => 'x', 0 => 'y'], Config::get('s.items'));
    }

    #[DataProvider('listOverrideProvider')]
    public function testEnvironmentOverrideOfListsAndMismatchedShapes(string $key, mixed $expected): void
    {
        Config::load($this->fixturesPath, 'production');

        $this->assertSame($expected, Config::get($key));
    }

    public function testEnvironmentOverridePreservesBaseValues(): void
    {
        Config::load($this->fixturesPath, 'production');

        $this->assertSame('Sloop', Config::get('app.name'));
        $this->assertSame('myapp', Config::get('database.name'));
    }

    public function testEnvironmentOverrideOnlyAffectsSpecifiedKeys(): void
    {
        Config::load($this->fixturesPath, 'production');

        $this->assertSame('localhost', Config::get('database.host'));
        $this->assertSame(3306, Config::get('database.port'));
        $this->assertSame('myapp', Config::get('database.name'));
        $this->assertTrue(Config::get('database.pooling'));
    }
}
