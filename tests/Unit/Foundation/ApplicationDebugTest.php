<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Foundation;

use Monolog\Handler\TestHandler;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Sloop\Config\Config;
use Sloop\Config\InvalidConfigException;
use Sloop\Foundation\Application;
use Sloop\Foundation\Path;
use Sloop\Log\Log;
use Sloop\Log\LogManager;
use Sloop\Support\Env;
use Sloop\Tests\Support\JsonBodyAssertions;
use Sloop\Tests\Support\ThrowsAssertions;
use Sloop\Validation\ValidationMessages;

final class ApplicationDebugTest extends TestCase
{
    use JsonBodyAssertions;

    use ThrowsAssertions;

    private const string BROWSER = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';

    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/sloop_app_debug_test_' . bin2hex(random_bytes(8));
        mkdir($this->tmpDir);
        mkdir($this->tmpDir . '/config');
        mkdir($this->tmpDir . '/routes');
        file_put_contents($this->tmpDir . '/routes/api.php', '<?php
            $router->get("/generic", \Sloop\Tests\Unit\Foundation\Stub\ThrowingController::class, "generic");
            $router->get("/domain", \Sloop\Tests\Unit\Foundation\Stub\ThrowingController::class, "domain");
            $router->post("/posted", \Sloop\Tests\Unit\Http\Stub\Validated\ValidatedController::class, "create");
            $router->get("/validated", \Sloop\Tests\Unit\Http\Stub\Validated\ValidatedController::class, "create");
            $router->get("/broken", \Sloop\Tests\Unit\Foundation\Stub\ThrowingController::class, "genericBrokenText");
        ');

        $this->resetState();
    }

    protected function tearDown(): void
    {
        $this->resetState();

        foreach (['config/app.php', 'config/middleware.php', 'routes/api.php'] as $file) {
            if (is_file($this->tmpDir . '/' . $file)) {
                unlink($this->tmpDir . '/' . $file);
            }
        }
        rmdir($this->tmpDir . '/config');
        rmdir($this->tmpDir . '/routes');
        rmdir($this->tmpDir);
    }

    private function resetState(): void
    {
        Path::reset();
        Config::reset();
        Env::reset();
        Log::reset();
        ValidationMessages::reset();
    }

    private function writeConfig(string $file, string $value): void
    {
        file_put_contents($this->tmpDir . '/config/' . $file, '<?php return ' . $value . ';');
    }

    private function get(string $path, string $accept): ResponseInterface
    {
        $app     = new Application($this->tmpDir);
        $manager = $app->container->get(LogManager::class);
        $this->assertInstanceOf(LogManager::class, $manager);
        $manager->channel()->setHandlers([new TestHandler()]);

        return $app->run(new ServerRequest('GET', $path, ['Accept' => $accept]));
    }

    public function testABrowserGetsAPageWithTheDetailWhenDebugIsTrue(): void
    {
        $this->writeConfig('app.php', '["debug" => true]');

        $response = $this->get('/generic', self::BROWSER);
        $body     = (string) $response->getBody();

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame('Accept', $response->getHeaderLine('Vary'));
        $this->assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        $this->assertStringContainsString('<h1>500 RuntimeException</h1>', $body);
        $this->assertStringContainsString('<pre>secret internal detail</pre>', $body);
        $this->assertStringContainsString('ThrowingController.php:', $body);
    }

    public function testAnotherClientGetsTheDetailInJsonWhenDebugIsTrue(): void
    {
        $this->writeConfig('app.php', '["debug" => true]');

        $response = $this->get('/generic', '*/*');
        $body     = $this->decodeJsonBody($response);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('Accept', $response->getHeaderLine('Vary'));
        $this->assertIsArray($body['error'] ?? null);
        $this->assertSame('secret internal detail', $body['error']['message'] ?? null);
        $this->assertSame(500, $body['error']['status'] ?? null);
        $this->assertIsArray($body['error']['errors'] ?? null);
        $this->assertSame(['exception'], array_keys($body['error']['errors']));
        $this->assertIsArray($body['error']['errors']['exception']);
        $this->assertCount(1, $body['error']['errors']['exception']);
        $this->assertIsArray($body['error']['errors']['exception'][0]);
        $this->assertSame(['class', 'message', 'file', 'trace'], array_keys($body['error']['errors']['exception'][0]));
        $this->assertSame(\RuntimeException::class, $body['error']['errors']['exception'][0]['class']);
    }

    public function testAMessageThatIsNotUtf8IsAnsweredInJsonWhenDebugIsTrue(): void
    {
        $this->writeConfig('app.php', '["debug" => true]');

        $body = $this->decodeJsonBody($this->get('/broken', '*/*'));

        $this->assertIsArray($body['error'] ?? null);
        $this->assertSame("bad \u{FFFD} byte", $body['error']['message'] ?? null);
    }

    public function testAnExceptionFromAGlobalMiddlewareGetsThePageToo(): void
    {
        $this->writeConfig('app.php', '["debug" => true]');
        $this->writeConfig('middleware.php', '[\Sloop\Tests\Unit\Foundation\Stub\ReflectionThrowingMiddleware::class]');

        $response = $this->get('/generic', self::BROWSER);

        $this->assertSame('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        $this->assertStringContainsString('ReflectionThrowingMiddleware.php:', (string) $response->getBody());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function configsWithoutDebug(): iterable
    {
        yield 'false' => ['["debug" => false]'];
        yield 'null' => ['["debug" => null]'];
        yield 'not written' => ['["name" => "shop"]'];
    }

    #[DataProvider('configsWithoutDebug')]
    public function testNoClientGetsTheDetailWithoutDebug(string $config): void
    {
        $this->writeConfig('app.php', $config);

        $response = $this->get('/generic', self::BROWSER);

        $this->assertSame(['error' => ['message' => 'Server Error', 'status' => 500]], $this->decodeJsonBody($response));
        $this->assertFalse($response->hasHeader('Vary'));
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function expectedErrors(): iterable
    {
        yield 'a DomainException' => ['/domain', 422, 'Order already shipped'];
        yield 'no route' => ['/missing', 404, 'Not Found'];
        yield 'another method' => ['/posted', 405, 'Method Not Allowed'];
    }

    #[DataProvider('expectedErrors')]
    public function testAnExpectedErrorIsTheSameJsonWhenDebugIsTrue(string $path, int $status, string $message): void
    {
        $this->writeConfig('app.php', '["debug" => true]');

        $response = $this->get($path, self::BROWSER);

        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame(['error' => ['message' => $message, 'status' => $status]], $this->decodeJsonBody($response));
        $this->assertFalse($response->hasHeader('Vary'));
    }

    public function testAnInputThatFailsValidationIsTheSameJsonWhenDebugIsTrue(): void
    {
        $this->writeConfig('app.php', '["debug" => true]');
        $withDebug = $this->get('/validated', self::BROWSER);

        $this->resetState();
        $this->writeConfig('app.php', '["debug" => false]');
        $without = $this->get('/validated', self::BROWSER);

        $this->assertSame(422, $withDebug->getStatusCode());
        $this->assertSame((string) $without->getBody(), (string) $withDebug->getBody());
        $this->assertSame($without->getHeaders(), $withDebug->getHeaders());
    }

    public function testFindsTheHtmlTypeInWhateverCaseItIsWritten(): void
    {
        $this->writeConfig('app.php', '["debug" => true]');

        $this->assertSame(
            'text/html; charset=utf-8',
            $this->get('/generic', 'Text/HTML')->getHeaderLine('Content-Type'),
        );
    }

    public function testBootFailsForADebugThatIsNotABool(): void
    {
        $this->writeConfig('app.php', '["debug" => "true"]');

        $e = $this->assertThrows(InvalidConfigException::class, fn () => new Application($this->tmpDir));

        $this->assertStringContainsString('app.debug', $e->getMessage());
    }
}
