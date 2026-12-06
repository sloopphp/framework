<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Foundation;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sloop\Error\DomainException;
use Sloop\Foundation\Path;
use Sloop\Http\HttpStatus;
use Sloop\Tests\Support\ThrowsAssertions;

final class PathTest extends TestCase
{
    use ThrowsAssertions;

    private string $fixturePath;

    protected function setUp(): void
    {
        $resolved = realpath(__DIR__ . '/../../..');
        $this->assertIsString($resolved, 'Fixture path must exist');
        $this->fixturePath = $resolved;
        Path::reset();
    }

    protected function tearDown(): void
    {
        Path::reset();
    }

    // -------------------------------------------------------
    // init
    // -------------------------------------------------------

    public function testInitSucceedsWithValidDirectory(): void
    {
        Path::init($this->fixturePath);

        $this->assertTrue(Path::isInitialized());
    }

    public function testInitThrowsExceptionForNonExistentDirectory(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Base path does not exist: /nonexistent/path/that/does/not/exist');

        Path::init('/nonexistent/path/that/does/not/exist');
    }

    // -------------------------------------------------------
    // base
    // -------------------------------------------------------

    public function testBaseReturnsBasePath(): void
    {
        Path::init($this->fixturePath);

        $this->assertSame($this->fixturePath, Path::base());
    }

    public function testBaseAppendsRelativePath(): void
    {
        Path::init($this->fixturePath);

        $expected = $this->fixturePath . DIRECTORY_SEPARATOR . 'composer.json';
        $this->assertSame($expected, Path::base('composer.json'));
    }

    public function testBaseStripsLeadingSlash(): void
    {
        Path::init($this->fixturePath);

        $expected = $this->fixturePath . DIRECTORY_SEPARATOR . 'src';
        $this->assertSame($expected, Path::base('/src'));
    }

    public function testBaseThrowsExceptionWhenNotInitialized(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('Path has not been initialized');

        Path::base();
    }

    // -------------------------------------------------------
    // Directory accessors
    // -------------------------------------------------------

    public function testSrcReturnsSrcPath(): void
    {
        Path::init($this->fixturePath);

        $expected = $this->fixturePath . DIRECTORY_SEPARATOR . 'src';
        $this->assertSame($expected, Path::src());
    }

    public function testSrcAppendsRelativePath(): void
    {
        Path::init($this->fixturePath);

        $expected = $this->fixturePath . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Sloop';
        $this->assertSame($expected, Path::src('Sloop'));
    }

    public function testConfigReturnsConfigPath(): void
    {
        Path::init($this->fixturePath);

        $expected = $this->fixturePath . DIRECTORY_SEPARATOR . 'config';
        $this->assertSame($expected, Path::config());
    }

    public function testConfigAppendsRelativePath(): void
    {
        Path::init($this->fixturePath);

        $expected = $this->fixturePath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'middleware.php';
        $this->assertSame($expected, Path::config('middleware.php'));
    }

    public function testConfigStripsLeadingSeparatorFromRelativePath(): void
    {
        Path::init($this->fixturePath);

        $expected = $this->fixturePath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'middleware.php';
        $this->assertSame($expected, Path::config('/middleware.php'));
    }

    public function testStorageReturnsStoragePath(): void
    {
        Path::init($this->fixturePath);

        $expected = $this->fixturePath . DIRECTORY_SEPARATOR . 'storage';
        $this->assertSame($expected, Path::storage());
    }

    public function testPublicReturnsPublicPath(): void
    {
        Path::init($this->fixturePath);

        $expected = $this->fixturePath . DIRECTORY_SEPARATOR . 'public';
        $this->assertSame($expected, Path::public());
    }

    public function testRoutesReturnsRoutesPath(): void
    {
        Path::init($this->fixturePath);

        $expected = $this->fixturePath . DIRECTORY_SEPARATOR . 'routes';
        $this->assertSame($expected, Path::routes());
    }

    public function testTestsReturnsTestsPath(): void
    {
        Path::init($this->fixturePath);

        $expected = $this->fixturePath . DIRECTORY_SEPARATOR . 'tests';
        $this->assertSame($expected, Path::tests());
    }

    // -------------------------------------------------------
    // reset
    // -------------------------------------------------------

    public function testResetClearsInitializedState(): void
    {
        Path::init($this->fixturePath);
        $this->assertTrue(Path::isInitialized());

        Path::reset();
        $this->assertFalse(Path::isInitialized());
    }

    // -------------------------------------------------------
    // Helper functions
    // -------------------------------------------------------

    public function testBasePathHelperFunction(): void
    {
        Path::init($this->fixturePath);

        $this->assertSame(Path::base(), base_path());
        $this->assertSame(Path::base('src'), base_path('src'));
    }

    public function testSrcPathHelperFunction(): void
    {
        Path::init($this->fixturePath);

        $this->assertSame(Path::src(), src_path());
    }

    public function testConfigPathHelperFunction(): void
    {
        Path::init($this->fixturePath);

        $this->assertSame(Path::config(), config_path());
    }

    public function testStoragePathHelperFunction(): void
    {
        Path::init($this->fixturePath);

        $this->assertSame(Path::storage(), storage_path());
    }

    public function testPublicPathHelperFunction(): void
    {
        Path::init($this->fixturePath);

        $this->assertSame(Path::public(), public_path());
    }

    public function testRoutesPathHelperFunction(): void
    {
        Path::init($this->fixturePath);

        $this->assertSame(Path::routes(), routes_path());
    }

    public function testTestsPathHelperFunction(): void
    {
        Path::init($this->fixturePath);

        $this->assertSame(Path::tests(), tests_path());
    }

    public function testInitRejectsAnEmptyStringAsAnInvalidArgument(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Base path must not be empty');

        Path::init('');
    }

    public function testInitRejectsAPathWithANulByteAsAnInvalidArgument(): void
    {
        $thrown = $this->assertThrows(InvalidArgumentException::class, fn () => Path::init($this->fixturePath . "\0tail"));

        $this->assertSame('Base path must not contain a NUL byte.', $thrown->getMessage());
        $this->assertFalse(Path::isInitialized());
    }

    // -------------------------------------------------------
    // Folding and the directory boundary
    // -------------------------------------------------------

    public function testStorageFoldsDotDotThatStaysInsideTheDirectory(): void
    {
        Path::init($this->fixturePath);

        $expected = $this->fixturePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'app.log';
        $this->assertSame($expected, Path::storage('cache/../logs/app.log'));
    }

    public function testStorageDropsDotAndEmptySegments(): void
    {
        Path::init($this->fixturePath);

        $expected = $this->fixturePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'views';
        $this->assertSame($expected, Path::storage('./cache//views/.'));
    }

    public function testStorageReturnsTheDirectoryItselfWhenDotDotFoldsBackToIt(): void
    {
        Path::init($this->fixturePath);

        $this->assertSame(Path::storage(), Path::storage('logs/..'));
    }

    public function testStorageKeepsATrailingSeparatorWhenDotDotFoldsBackToTheDirectory(): void
    {
        Path::init($this->fixturePath);

        $this->assertSame(Path::storage() . DIRECTORY_SEPARATOR, Path::storage('logs/../'));
    }

    public function testStorageKeepsATrailingSeparator(): void
    {
        Path::init($this->fixturePath);

        $expected = $this->fixturePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR;
        $this->assertSame($expected, Path::storage('uploads/'));
    }

    /**
     * @return array<string, array{\Closure(): string, string}>
     */
    public static function pathsOutsideTheirDirectoryProvider(): array
    {
        return [
            'storage above the base'        => [static fn (): string => Path::storage('../../etc/passwd'), '../../etc/passwd'],
            'storage into a sibling'        => [static fn (): string => Path::storage('logs/../../config/app.php'), 'logs/../../config/app.php'],
            'base above the base'           => [static fn (): string => Path::base('../outside'), '../outside'],
            'config above the directory'    => [static fn (): string => Path::config('../routes/api.php'), '../routes/api.php'],
            'src above the directory'       => [static fn (): string => Path::src('..'), '..'],
            'public above the directory'    => [static fn (): string => Path::public('../x'), '../x'],
            'routes above the directory'    => [static fn (): string => Path::routes('../x'), '../x'],
            'tests above the directory'     => [static fn (): string => Path::tests('../x'), '../x'],
            'storage_path above the base'   => [static fn (): string => storage_path('../../etc/passwd'), '../../etc/passwd'],
            'base_path above the base'      => [static fn (): string => base_path('..'), '..'],
        ];
    }

    /**
     * @param \Closure(): string $call
     */
    #[DataProvider('pathsOutsideTheirDirectoryProvider')]
    public function testRefusesAPathOutsideItsDirectory(\Closure $call, string $given): void
    {
        Path::init($this->fixturePath);

        $thrown = $this->assertThrows(DomainException::class, $call);

        $this->assertSame(DomainException::class, $thrown::class);
        $this->assertSame(HttpStatus::BadRequest, $thrown->statusCode);
        $this->assertSame('The path points outside its directory.', $thrown->getMessage());
        $this->assertStringNotContainsString($given, $thrown->getMessage());
        $this->assertStringNotContainsString($this->fixturePath, $thrown->getMessage());
    }

    public function testRefusesAPathWithANulByte(): void
    {
        Path::init($this->fixturePath);

        $thrown = $this->assertThrows(DomainException::class, static fn (): string => Path::storage("logs/a\0b"));

        $this->assertSame(DomainException::class, $thrown::class);
        $this->assertSame(HttpStatus::BadRequest, $thrown->statusCode);
        $this->assertSame('The path must not contain a NUL byte.', $thrown->getMessage());
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testFollowsNoLinkSoADeveloperLinkLeavingTheDirectoryStaysUsable(): void
    {
        $base = sys_get_temp_dir() . '/sloop_test_path_' . bin2hex(random_bytes(8));
        mkdir($base . '/public', 0777, true);
        mkdir($base . '/cdn');
        symlink($base . '/cdn', $base . '/public/storage');

        try {
            Path::init($base);
            $real = realpath($base);
            $this->assertIsString($real);

            $this->assertSame($real . '/public/storage/a.png', Path::public('storage/a.png'));
        } finally {
            unlink($base . '/public/storage');
            rmdir($base . '/cdn');
            rmdir($base . '/public');
            rmdir($base);
        }
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testKeepsABackslashAsPartOfANameOnLinux(): void
    {
        Path::init($this->fixturePath);

        $this->assertSame($this->fixturePath . '/storage/a\\..\\..\\b', Path::storage('a\\..\\..\\b'));
    }

    #[RequiresOperatingSystemFamily('Windows')]
    public function testFoldsBackslashesAndJoinsWithTheWindowsSeparator(): void
    {
        Path::init($this->fixturePath);

        $this->assertSame($this->fixturePath . '\\storage\\a\\b\\c', Path::storage('a/b\\c'));
        $this->assertSame($this->fixturePath . '\\storage\\logs\\app.log', Path::storage('logs/app.log'));
        $thrown = $this->assertThrows(DomainException::class, static fn (): string => Path::storage('..\\..\\x'));
        $this->assertSame('The path points outside its directory.', $thrown->getMessage());
    }

    public function testInitRejectsAPathToAFile(): void
    {
        $thrown = $this->assertThrows(RuntimeException::class, static fn () => Path::init(__FILE__));

        $this->assertSame(RuntimeException::class, $thrown::class);
        $this->assertSame('Base path is not a directory: ' . __FILE__, $thrown->getMessage());
        $this->assertFalse(Path::isInitialized());
    }
}
