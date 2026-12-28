<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Error;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sloop\Error\ExceptionDetail;
use Sloop\Tests\Unit\Validation\Stub\AppChars;
use Sloop\Tests\Unit\Validation\Stub\Suit;

final class ExceptionDetailTest extends TestCase
{
    private string|false $ignoreArgs;

    protected function setUp(): void
    {
        // Whether PHP collects arguments depends on the php.ini of the machine.
        $this->ignoreArgs = ini_set('zend.exception_ignore_args', '0');
    }

    protected function tearDown(): void
    {
        ini_set('zend.exception_ignore_args', (string) $this->ignoreArgs);
    }

    private function thrownWith(mixed ...$values): RuntimeException
    {
        return new RuntimeException('boom');
    }

    private function thrownWithSecret(string $user, #[\SensitiveParameter] string $password): RuntimeException
    {
        return new RuntimeException($user . ' with a password of ' . \strlen($password) . ' bytes');
    }

    public function testDescribesTheExceptionThenItsCauses(): void
    {
        $cause     = new \LogicException('inner');
        $exception = new RuntimeException('outer', 0, $cause);

        $details = ExceptionDetail::of($exception);

        $this->assertCount(2, $details);
        $this->assertSame(RuntimeException::class, $details[0]['class']);
        $this->assertSame('outer', $details[0]['message']);
        $this->assertSame(__FILE__ . ':' . $exception->getLine(), $details[0]['file']);
        $this->assertSame(\LogicException::class, $details[1]['class']);
        $this->assertSame('inner', $details[1]['message']);
        $this->assertSame(__FILE__ . ':' . $cause->getLine(), $details[1]['file']);
    }

    public function testAFrameNamesTheCallAndWhereItWasMade(): void
    {
        $exception = $this->thrownWith('report.csv');
        $line      = __LINE__ - 1;

        $this->assertSame(
            __FILE__ . ':' . $line . ' ' . self::class . "->thrownWith('report.csv')",
            ExceptionDetail::of($exception)[0]['trace'][0],
        );
    }

    public function testAFrameOfAFunctionHasNoClass(): void
    {
        $exceptions = array_map(static fn (string $value): RuntimeException => new RuntimeException($value), ['a']);

        $trace = ExceptionDetail::of($exceptions[0])[0]['trace'];

        // PHP calls the closure from inside array_map(), so that frame has no file.
        $this->assertStringStartsWith('[internal function] ', $trace[0]);
        $this->assertStringEndsWith("('a')", $trace[0]);
        $this->assertStringEndsWith(' array_map(Closure, array(1))', $trace[1]);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function arguments(): iterable
    {
        yield 'null' => [null, 'null'];
        yield 'true' => [true, 'true'];
        yield 'false' => [false, 'false'];
        yield 'int' => [42, '42'];
        yield 'float' => [1.0, '1.0'];
        yield 'not a number' => [\NAN, 'NAN'];
        yield 'array' => [['a' => 1, 'b' => 2], 'array(2)'];
        yield 'object' => [new \ArrayObject(), 'ArrayObject'];
        yield 'enum case' => [Suit::Hearts, Suit::class . '::Hearts'];
        yield 'backed enum case' => [AppChars::Greek, AppChars::class . '::Greek'];
        yield 'object of an anonymous class' => [new class () extends \ArrayObject {}, 'ArrayObject@anonymous'];
        yield 'string of the longest length kept' => ['い' . str_repeat('あ', 31), "'い" . str_repeat('あ', 31) . "'"];
        yield 'string one character longer' => ['い' . str_repeat('あ', 32), "'い" . str_repeat('あ', 31) . "...'"];
        yield 'string of four-byte characters' => [str_repeat('😀', 32), "'" . str_repeat('😀', 32) . "'"];
        yield 'longer string of four-byte characters' => ['😎' . str_repeat('😀', 32), "'😎" . str_repeat('😀', 31) . "...'"];
        yield 'bytes that are not UTF-8' => ["a\xFFb", "'a\u{FFFD}b'"];
        yield 'long string of bytes that are not UTF-8' => [str_repeat("\xFF", 200), "'" . str_repeat("\u{FFFD}", 32) . "...'"];
    }

    #[DataProvider('arguments')]
    public function testWritesAnArgumentAsShortText(mixed $value, string $expected): void
    {
        $this->assertStringEndsWith(
            '->thrownWith(' . $expected . ')',
            ExceptionDetail::of($this->thrownWith($value))[0]['trace'][0],
        );
    }

    public function testWritesAResourceByItsType(): void
    {
        $stream = fopen('php://memory', 'r');

        $this->assertStringEndsWith(
            '->thrownWith(resource (stream))',
            ExceptionDetail::of($this->thrownWith($stream))[0]['trace'][0],
        );
    }

    public function testSeparatesArgumentsWithACommaAndDoesNotShowASensitiveOne(): void
    {
        $this->assertStringEndsWith(
            "->thrownWithSecret('taro', SensitiveParameterValue)",
            ExceptionDetail::of($this->thrownWithSecret('taro', 'hunter2'))[0]['trace'][0],
        );
    }

    public function testAFrameHasNoArgumentsWhenPhpDoesNotCollectThem(): void
    {
        ini_set('zend.exception_ignore_args', '1');

        $this->assertStringEndsWith(
            '->thrownWith()',
            ExceptionDetail::of($this->thrownWith('report.csv'))[0]['trace'][0],
        );
    }

    public function testReplacesBytesOfTheMessageThatAreNotUtf8(): void
    {
        $this->assertSame("a\u{FFFD}b", ExceptionDetail::of(new RuntimeException("a\xFFb"))[0]['message']);
    }

    public function testReplacesBytesOfNamesAndPathsThatAreNotUtf8(): void
    {
        $path = sys_get_temp_dir() . '/sloop_exception_detail_' . bin2hex(random_bytes(8)) . '.php';
        // The exception names its own file: not every file system stores such a name.
        file_put_contents($path, str_replace('@', "\xFF", '<?php
            namespace Sloop\Tests\NotUtf8;
            enum Kind@ { case One@; }
            class Thing@ {}
            class Failure@ extends \RuntimeException {
                public function __construct() { $this->file = "/app/report@.php"; $this->line = 6; }
            }
            function fail@(mixed ...$values): Failure@ { return new Failure@(); }
            return fail@(Kind@::One@, new Thing@());
        '));
        try {
            $exception = require $path;
        } finally {
            unlink($path);
        }
        $this->assertInstanceOf(RuntimeException::class, $exception);

        $detail = ExceptionDetail::of($exception)[0];

        $this->assertSame("Sloop\\Tests\\NotUtf8\\Failure\u{FFFD}", $detail['class']);
        $this->assertSame("/app/report\u{FFFD}.php:6", $detail['file']);
        $this->assertStringEndsWith(
            " Sloop\\Tests\\NotUtf8\\fail\u{FFFD}(Sloop\\Tests\\NotUtf8\\Kind\u{FFFD}::One\u{FFFD}, Sloop\\Tests\\NotUtf8\\Thing\u{FFFD})",
            $detail['trace'][0],
        );
    }

    public function testNamesAnAnonymousClassWithoutItsPath(): void
    {
        $exception = new class ('boom') extends RuntimeException {
            public static function make(): self
            {
                return new self('made');
            }
        };

        $detail = ExceptionDetail::of($exception::make())[0];

        $this->assertSame('RuntimeException@anonymous', $detail['class']);
        $this->assertStringEndsWith(' RuntimeException@anonymous::make()', $detail['trace'][0]);
    }

    public function testNamesAClosureOfAnAnonymousClassWithoutItsPath(): void
    {
        $maker = new class () {
            public function make(): RuntimeException
            {
                return (static fn (): RuntimeException => new RuntimeException('made'))();
            }
        };
        $line  = __LINE__ - 3;

        $this->assertStringEndsWith(
            ' class@anonymous::{closure:class@anonymous::make():' . $line . '}()',
            ExceptionDetail::of($maker->make())[0]['trace'][0],
        );
    }
}
