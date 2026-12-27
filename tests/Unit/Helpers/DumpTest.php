<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Helpers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DumpTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $scripts = [];

    protected function tearDown(): void
    {
        foreach ($this->scripts as $script) {
            unlink($script);
        }
        $this->scripts = [];
    }

    private function captured(callable $act): string
    {
        ob_start();
        try {
            $act();
        } finally {
            $output = ob_get_clean();
        }

        return (string) $output;
    }

    private function script(string $code): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sloop_dump_');
        if ($path === false) {
            self::fail('Could not create a script');
        }
        $this->scripts[] = $path;
        file_put_contents($path, '<?php require ' . var_export(\dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ";\n" . $code);

        return $path;
    }

    /**
     * @return array{string, int} Output and exit status
     */
    private function runScript(string $code): array
    {
        $process = proc_open([\PHP_BINARY, $this->script($code)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if ($process === false) {
            self::fail('Could not start PHP');
        }
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        $status = proc_close($process);
        $this->assertSame('', $errors);

        return [$output, $status];
    }

    /**
     * @param resource $log
     */
    private function address(mixed $log): string
    {
        $started = '';
        // Warnings of extensions can come before the line with the address.
        while (($line = fgets($log)) !== false) {
            if (preg_match('~http://127\.0\.0\.1:\d+~', $line, $matches) === 1) {
                return $matches[0];
            }
            $started .= $line;
        }

        self::fail('The server did not start: ' . $started);
    }

    /**
     * @return array{int, array<string, list<string>>, string} Status, headers by lowercase name and body
     */
    private function request(string $code, string $accept): array
    {
        $server = proc_open(
            [\PHP_BINARY, '-d', 'output_buffering=4096', '-d', 'display_errors=1', '-S', '127.0.0.1:0', $this->script($code)],
            [1 => ['file', \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if ($server === false) {
            self::fail('Could not start the server');
        }

        try {
            $context = stream_context_create(['http' => ['header' => 'Accept: ' . $accept, 'ignore_errors' => true, 'timeout' => 10]]);
            $stream  = fopen($this->address($pipes[2]) . '/', 'rb', false, $context);
            if ($stream === false) {
                self::fail('Could not reach the server');
            }
            $body  = (string) stream_get_contents($stream);
            $lines = stream_get_meta_data($stream)['wrapper_data'] ?? [];
        } finally {
            proc_terminate($server);
            fclose($pipes[2]);
            proc_close($server);
        }

        $status  = 0;
        $headers = [];
        foreach (\is_array($lines) ? $lines : [] as $line) {
            if (!\is_string($line)) {
                continue;
            }
            if (preg_match('~^HTTP/\S+ (\d+)~', $line, $matches) === 1) {
                $status = (int) $matches[1];
                continue;
            }
            [$name, $value]               = explode(':', $line, 2) + [1 => ''];
            $headers[strtolower($name)][] = trim($value);
        }

        return [$status, $headers, $body];
    }

    public function testDumpWritesToTheOutputBufferWithThePlaceOfTheCall(): void
    {
        $line = __LINE__ + 1;
        $this->assertSame(__FILE__ . ':' . $line . "\nid: 5\n", $this->captured(static fn () => dump(id: 5)));
    }

    public function testDumpCalledByPhpItselfShowsTheNearestPlace(): void
    {
        $line = __LINE__ + 1;
        $this->assertStringStartsWith(__FILE__ . ':' . $line . "\n", $this->captured(static fn () => array_map(dump(...), [5])));
    }

    public function testDumpGoesOnAndDdEndsTheScriptWithAFailure(): void
    {
        [$output, $status] = $this->runScript("dump(1);\ndd(2);\necho 'not reached';");

        $this->assertSame(1, $status);
        $this->assertStringContainsString(":2\n1\n", $output);
        $this->assertStringEndsWith(":3\n2\n", $output);
    }

    public function testATerminalGetsColors(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('proc_open() has no pty on Windows');
        }

        $process = proc_open([\PHP_BINARY, $this->script('dump(5);')], [1 => ['pty']], $pipes, null, ['TERM' => 'xterm']);
        if ($process === false) {
            self::fail('Could not start PHP');
        }
        $place = (string) fgets($pipes[1]);
        $value = (string) fgets($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        $this->assertStringStartsWith("\e[4m", $place);
        $this->assertSame("\e[36m5\e[0m", rtrim($value));
    }

    public function testABufferTakesTheDumpEvenOnATerminal(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('proc_open() has no pty on Windows');
        }

        $process = proc_open([\PHP_BINARY, $this->script("ob_start(); dump(5); ob_end_clean(); echo 'done', PHP_EOL;")], [1 => ['pty']], $pipes);
        if ($process === false) {
            self::fail('Could not start PHP');
        }
        $output = (string) fgets($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        $this->assertSame('done', rtrim($output));
    }

    public function testAReaderThatStopsEarlyEndsTheScriptQuietly(): void
    {
        $code    = "dump(str_repeat('a', 1000000)); fwrite(STDERR, 'not reached');";
        $process = proc_open([\PHP_BINARY, '-d', 'display_errors=stderr', $this->script($code)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if ($process === false) {
            self::fail('Could not start PHP');
        }
        fclose($pipes[1]);

        $this->assertSame('', stream_get_contents($pipes[2]));
        proc_close($process);
    }

    public function testDumpGoesWhereEchoDoesAfterStdoutIsReplaced(): void
    {
        $run = function (string $write): array {
            $log    = $this->script('');
            $result = $this->runScript('fclose(STDOUT); $log = fopen(' . var_export($log, true) . ", 'wb');\n" . $write);

            return [...$result, str_ends_with((string) file_get_contents($log), "5\n")];
        };

        // Where it goes differs by system: on Linux the file takes the place of STDOUT.
        $this->assertSame($run('echo 5, "\n";'), $run('dump(5);'));
    }

    public function testDdLeavesTheHeadersAloneWhenAValueCannotBeRead(): void
    {
        [$status, $headers] = $this->request(
            "final class Broken { public function __debugInfo(): array { throw new LogicException(); } }\n"
                . "try { dd(new Broken()); } catch (LogicException) { header('Content-Type: text/plain', false); }",
            'text/html',
        );

        $this->assertSame(200, $status);
        $this->assertSame(['text/plain;charset=UTF-8'], $headers['content-type']);
        $this->assertArrayNotHasKey('x-content-type-options', $headers);
    }

    public function testAFunctionDefinedBeforeIsKept(): void
    {
        $code = '<?php function dump() { echo "mine"; } require ' . var_export(\dirname(__DIR__, 3) . '/src/Sloop/Helpers/dump.php', true) . '; dump(1); echo function_exists("dd") ? " dd" : "";';
        $path = $this->script('');
        file_put_contents($path, $code);
        $process = proc_open([\PHP_BINARY, $path], [1 => ['pipe', 'w']], $pipes);
        if ($process === false) {
            self::fail('Could not start PHP');
        }

        $this->assertSame('mine dd', stream_get_contents($pipes[1]));
        $this->assertSame(0, proc_close($process));
    }

    /**
     * @param non-empty-string $start
     */
    #[DataProvider('acceptProvider')]
    public function testDdAnswersARequestInTheFormItAccepts(string $accept, string $type, string $start): void
    {
        [$status, $headers, $body] = $this->request("dd('<b>');", $accept);

        $this->assertSame(500, $status);
        $this->assertSame([$type], $headers['content-type']);
        $this->assertSame(['nosniff'], $headers['x-content-type-options']);
        $this->assertStringStartsWith($start, $body);
        $this->assertStringNotContainsString('<b>', $body);
    }

    /**
     * @return array<string, array{string, string, non-empty-string}>
     */
    public static function acceptProvider(): array
    {
        return [
            'browser' => ['text/html,*/*;q=0.8', 'text/html; charset=utf-8', '<pre>'],
            'client'  => ['*/*', 'application/json', '{"dump":'],
        ];
    }

    public function testDumpLeavesTheHeadersToTheResponse(): void
    {
        [$status, $headers, $body] = $this->request("dump(1);\nhttp_response_code(422);\nheader('Content-Type: application/json', false);\necho '{}';", '*/*');

        $this->assertSame(422, $status);
        $this->assertSame(['application/json'], $headers['content-type']);
        $this->assertStringEndsWith(':2","values":[1]}' . "\n{}", $body);
    }

    public function testDdAfterADumpStillSetsTheTypeNothingElseSet(): void
    {
        [$status, $headers] = $this->request('dump(1); dd(2);', '*/*');

        $this->assertSame(500, $status);
        $this->assertSame(['application/json'], $headers['content-type']);
    }

    public function testDdReplacesATypeSetForOutputThatNeverCame(): void
    {
        [$status, $headers] = $this->request("header('Content-Type: application/json');\ndd(1);", 'text/html');

        $this->assertSame(500, $status);
        $this->assertSame(['text/html; charset=utf-8'], $headers['content-type']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function contentTypeNameProvider(): array
    {
        return ['usual case' => ['Content-Type'], 'lower case' => ['content-type']];
    }

    #[DataProvider('contentTypeNameProvider')]
    public function testDdKeepsTheTypeOfOutputThatWaitsInABuffer(string $name): void
    {
        [$status, $headers, $body] = $this->request("header('" . $name . ": application/json');\necho '\"<i>\"';\nob_start();\ndd(1);", 'text/html');

        $this->assertSame(500, $status);
        $this->assertSame(['application/json'], $headers['content-type']);
        $this->assertSame(['nosniff'], $headers['x-content-type-options']);
        $this->assertStringStartsWith('"<i>"<pre>', $body);
    }

    public function testDdAfterOutputThatSentTheHeadersOnlyWritesTheValues(): void
    {
        [$status, , $body] = $this->request("echo 'x';\nob_end_flush();\nflush();\ndd(1);", '*/*');

        $this->assertSame(200, $status);
        $this->assertStringEndsWith('"values":[1]}' . "\n", $body);
        $this->assertStringNotContainsString('Warning', $body);
    }
}
