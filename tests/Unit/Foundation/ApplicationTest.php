<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Foundation;

use Monolog\Handler\StreamHandler;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Uri;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Sloop\Clock\SystemClock;
use Sloop\Config\Config;
use Sloop\Config\InvalidConfigException;
use Sloop\Container\Container;
use Sloop\Container\ContainerException;
use Sloop\Database\Config\ValidatedConfig;
use Sloop\Database\Connection;
use Sloop\Database\ConnectionManager;
use Sloop\Database\Exception\DatabaseConfigException;
use Sloop\Database\Exception\QueryException;
use Sloop\Database\Factory\ConnectionFactory;
use Sloop\Database\Factory\PdoConnectionFactory;
use Sloop\Database\Replica\ApcuDeadReplicaCache;
use Sloop\Database\Replica\DeadReplicaCache;
use Sloop\Database\Replica\InMemoryDeadReplicaCache;
use Sloop\Database\Replica\RandomReplicaSelector;
use Sloop\Database\Replica\ReplicaSelector;
use Sloop\Database\Replica\ReplicaSelectorRegistry;
use Sloop\Error\ExceptionHandler;
use Sloop\Foundation\Application;
use Sloop\Foundation\Path;
use Sloop\Http\Request\FormBody;
use Sloop\Http\Request\JsonBody;
use Sloop\Http\Response\ResponseFormatterInterface;
use Sloop\Log\Exception\LogConfigException;
use Sloop\Log\Log;
use Sloop\Log\LogManager;
use Sloop\Log\TraceContext;
use Sloop\Routing\Router;
use Sloop\Support\Env;
use Sloop\Tests\Support\JsonBodyAssertions;
use Sloop\Tests\Support\ThrowsAssertions;
use Sloop\Tests\Unit\Foundation\Stub\ChannelFactoryWithUnboundDependency;
use Sloop\Tests\Unit\Foundation\Stub\HealthController;
use Sloop\Tests\Unit\Foundation\Stub\InvalidChannelFactory;
use Sloop\Tests\Unit\Foundation\Stub\MiddlewareWithUnboundDependency;
use Sloop\Tests\Unit\Foundation\Stub\TestChannelFactory;
use Sloop\Tests\Unit\Foundation\Stub\UnboundDependency;
use Sloop\Tests\Unit\Http\Stub\DiService;
use Sloop\Validation\ValidationMessages;

/*
 * Integration tests for Application boot sequence and request dispatch.
 *
 * ## Deferred coverage (intentionally not tested in v0.1)
 *
 * - **`run(null)` → `createServerRequestFromGlobals()`, apart from uploads**:
 *   only the method, URI, `$_POST` and `$_FILES` are checked (see
 *   `runWithGlobals()`). The headers, query parameters, server parameters,
 *   body and cookies taken from the globals are not, and `php://input`
 *   cannot be set from a test at all. `getallheaders()` does not exist under
 *   the CLI either, so the tests here pass `run()` / `handle()` a request
 *   the test itself put through `JsonBody::parse()` or `FormBody::parse()`,
 *   and `JsonBodyTest` / `FormBodyTest` cover the parsing itself.
 *   `request_parse_body()` reads php://input as well, so the order of the
 *   two reads in `createServerRequestFromGlobals()` is checked only by hand
 *   on the built-in server.
 *
 * - **`bootLog()` resolution failure exceptions**: they run only if the
 *   Container hands back another type for a binding the constructor
 *   registered just before, and no test can change the binding in between.
 *   The lines are listed with that reason in `.claude/coverage-baseline.json`.
 */
final class ApplicationTest extends TestCase
{
    use ThrowsAssertions;

    use JsonBodyAssertions;

    private string $tmpDir;

    protected function setUp(): void
    {
        // uniqid() repeats across processes that start in the same microsecond, as
        // Infection's parallel runs do; a shared directory let one test read
        // another's routes file.
        $this->tmpDir = sys_get_temp_dir() . '/sloop_app_test_' . bin2hex(random_bytes(8));
        mkdir($this->tmpDir);
        mkdir($this->tmpDir . '/config');
        mkdir($this->tmpDir . '/routes');

        Path::reset();
        Config::reset();
        Env::reset();
        Log::reset();
        ValidationMessages::reset();
    }

    protected function tearDown(): void
    {
        Path::reset();
        Config::reset();
        Env::reset();
        Log::reset();
        ValidationMessages::reset();

        $this->cleanDir($this->tmpDir);
    }

    private function cleanDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->cleanDir($path) : unlink($path);
        }

        rmdir($dir);
    }

    private function writeConfig(string $filename, string $content): void
    {
        file_put_contents($this->tmpDir . '/config/' . $filename, $content);
    }

    private function writeRoutes(string $content): void
    {
        file_put_contents($this->tmpDir . '/routes/api.php', $content);
    }

    private function createRequest(string $method = 'GET', string $uri = '/'): ServerRequest
    {
        return new ServerRequest($method, new Uri($uri));
    }

    /**
     * @param array<string, mixed> $server
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files
     */
    private function runWithGlobals(array $server, array $post, array $files): ResponseInterface
    {
        $this->writeRoutes('<?php
            $router->post("/upload", \Sloop\Tests\Unit\Foundation\Stub\UploadController::class, "store");
        ');

        $backup = [$_SERVER, $_GET, $_POST, $_COOKIE, $_FILES];
        try {
            $_SERVER = $server;
            $_GET    = [];
            $_POST   = $post;
            $_COOKIE = [];
            $_FILES  = $files;

            return new Application($this->tmpDir)->run();
        } finally {
            [$_SERVER, $_GET, $_POST, $_COOKIE, $_FILES] = $backup;
        }
    }

    private function jsonRequest(string $body): ServerRequestInterface
    {
        $this->writeRoutes('<?php
            $router->post("/users", \Sloop\Tests\Unit\Foundation\Stub\JsonEchoController::class, "store");
        ');

        return JsonBody::parse(
            new ServerRequest('POST', new Uri('/users'), ['Content-Type' => 'application/json'], $body),
        );
    }

    /**
     * Replace the default log channel's handlers with a TestHandler.
     *
     * The ExceptionHandler singleton logs through this same cached Logger
     * instance, so records captured here are exactly what the error boundary
     * emitted (and nothing leaks to the real stream during tests).
     */
    private function captureLog(Application $app): TestHandler
    {
        $handler = new TestHandler();
        $manager = $app->container->get(LogManager::class);
        $this->assertInstanceOf(LogManager::class, $manager);
        $manager->channel()->setHandlers([$handler]);

        return $handler;
    }

    public function testBootsWithMinimalStructure(): void
    {
        new Application($this->tmpDir);

        $this->assertTrue(Path::isInitialized());
    }

    public function testLoadsConfigOnBoot(): void
    {
        $this->writeConfig('app.php', '<?php return ["name" => "TestApp"];');
        new Application($this->tmpDir);

        $this->assertTrue(Config::isLoaded());
        $this->assertSame('TestApp', Config::get('app.name'));
    }

    public function testFixesTheEnvironmentBeforeTheConfigIsRead(): void
    {
        $this->writeConfig('app.php', '<?php return ["name" => env("SLOOP_APP_TEST_NAME")];');
        putenv('SLOOP_APP_TEST_NAME=at-boot');
        try {
            new Application($this->tmpDir);
            putenv('SLOOP_APP_TEST_NAME=changed');

            $this->assertTrue(Env::isImmutable());
            $this->assertSame('at-boot', Config::get('app.name'));
            $this->assertSame('at-boot', Env::get('SLOOP_APP_TEST_NAME'));
        } finally {
            putenv('SLOOP_APP_TEST_NAME');
        }
    }

    public function testReadsAppEnvFromTheFixedEnvironment(): void
    {
        $this->writeConfig('app.php', '<?php return ["name" => "base"];');
        mkdir($this->tmpDir . '/config/staging');
        $this->writeConfig('staging/app.php', '<?php return ["name" => "staging"];');
        mkdir($this->tmpDir . '/config/production');
        $this->writeConfig('production/app.php', '<?php return ["name" => "production"];');

        $original = getenv('APP_ENV');
        putenv('APP_ENV=staging');
        try {
            Env::enableImmutable();
            putenv('APP_ENV=production');
            new Application($this->tmpDir);
        } finally {
            putenv($original === false ? 'APP_ENV' : 'APP_ENV=' . $original);
        }

        $this->assertSame('staging', Config::get('app.name'));
    }

    public function testLoadsValidationMessagesOnBoot(): void
    {
        mkdir($this->tmpDir . '/lang/en', 0777, true);
        file_put_contents($this->tmpDir . '/lang/en/validation.php', '<?php return ["required" => "{label} is missing"];');

        new Application($this->tmpDir);

        $this->assertSame('{label} is missing', ValidationMessages::get('required'));
    }

    public function testBootsWithoutLangDirectory(): void
    {
        new Application($this->tmpDir);

        $this->assertSame('The {label} field is required.', ValidationMessages::get('required'));
        ValidationMessages::load($this->tmpDir);
    }

    public function testReturns404ForUnknownRoute(): void
    {
        $app      = new Application($this->tmpDir);
        $response = $app->run($this->createRequest('GET', '/nonexistent'));
        $body     = $this->decodeJsonBody($response);
        $error    = $this->narrowToStringArray($body['error']);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('Not Found', $error['message']);
    }

    public function testRoutesFileIsLoaded(): void
    {
        $this->writeRoutes('<?php
            $router->get("/health", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "check");
        ');

        $app      = new Application($this->tmpDir);
        $response = $app->run($this->createRequest('GET', '/health'));
        $body     = $this->decodeJsonBody($response);
        $data     = $this->narrowToStringArray($body['data']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ok', $data['status']);
    }

    public function testHeadOnAGetRouteAnswersLikeGetWithoutABody(): void
    {
        $this->writeRoutes('<?php
            $router->get("/health", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "check");
            $router->get("/users/{id}", \Sloop\Tests\Unit\Foundation\Stub\UserController::class, "find");
        ');

        $app = new Application($this->tmpDir);

        foreach (['/health', '/users/42'] as $path) {
            $get  = $app->run($this->createRequest('GET', $path));
            $head = $app->run($this->createRequest('HEAD', $path));

            $this->assertSame(200, $head->getStatusCode(), $path);
            $this->assertSame($get->getHeaders(), $head->getHeaders(), $path);
            $this->assertNotSame('', (string) $get->getBody(), $path);
            $this->assertSame('', (string) $head->getBody(), $path);
        }
    }

    public function testHeadOnAnUnknownRouteAnswers404WithoutABody(): void
    {
        $response = new Application($this->tmpDir)->run($this->createRequest('HEAD', '/nonexistent'));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody());
    }

    public function testHeadWhoseActionThrowsAnswers500WithoutABody(): void
    {
        $this->writeRoutes('<?php
            $router->get("/boom", \Sloop\Tests\Unit\Foundation\Stub\ThrowingController::class, "generic");
        ');

        $app = new Application($this->tmpDir);
        $this->captureLog($app);

        $response = $app->run($this->createRequest('HEAD', '/boom'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody());
    }

    public function testHeadWhoseRequestCannotBeReadAnswers400WithoutABody(): void
    {
        $backup = [$_SERVER, $_GET, $_POST, $_COOKIE, $_FILES];
        try {
            $_SERVER = ['REQUEST_METHOD' => 'HEAD', 'REQUEST_URI' => 'http://:80/'];
            $_GET    = [];
            $_POST   = [];
            $_COOKIE = [];
            $_FILES  = [];

            $response = new Application($this->tmpDir)->run();
        } finally {
            [$_SERVER, $_GET, $_POST, $_COOKIE, $_FILES] = $backup;
        }

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody());
    }

    public function testAMethodThePathDoesNotAllowAnswers405WithAllow(): void
    {
        $this->writeRoutes('<?php
            $router->get("/health", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "check");
            $router->delete("/users/{id}", \Sloop\Tests\Unit\Foundation\Stub\UserController::class, "find");
        ');

        $app = new Application($this->tmpDir);

        foreach ([['POST', '/health', 'GET, HEAD'], ['OPTIONS', '/health', 'GET, HEAD'], ['PUT', '/users/7', 'DELETE'], ['GET', '/users/7', 'DELETE']] as [$method, $path, $allow]) {
            $response = $app->run($this->createRequest($method, $path));
            $body     = $this->decodeJsonBody($response);
            $error    = $this->narrowToStringArray($body['error']);

            $this->assertSame(405, $response->getStatusCode(), $method . ' ' . $path);
            $this->assertSame($allow, $response->getHeaderLine('Allow'), $method . ' ' . $path);
            $this->assertSame('Method Not Allowed', $error['message'], $method . ' ' . $path);
        }
    }

    public function testAMethodOnAPathNoRouteMatchesAnswers404WithoutAllow(): void
    {
        $this->writeRoutes('<?php
            $router->get("/health", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "check");
        ');

        $app = new Application($this->tmpDir);

        foreach (['OPTIONS', 'POST'] as $method) {
            $response = $app->run($this->createRequest($method, '/nonexistent'));

            $this->assertSame(404, $response->getStatusCode(), $method);
            $this->assertSame('', $response->getHeaderLine('Allow'), $method);
        }
    }

    public function testHeadOnAPathWithoutAGetRouteAnswers405WithoutABody(): void
    {
        $this->writeRoutes('<?php
            $router->post("/upload", \Sloop\Tests\Unit\Foundation\Stub\UploadController::class, "store");
        ');

        $response = new Application($this->tmpDir)->run($this->createRequest('HEAD', '/upload'));

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('POST', $response->getHeaderLine('Allow'));
        $this->assertSame('', (string) $response->getBody());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function methodsNotImplemented(): iterable
    {
        yield 'TRACE on a known path' => ['TRACE', '/health'];
        yield 'CONNECT on a known path' => ['CONNECT', '/health'];
        yield 'PROPFIND on a known path' => ['PROPFIND', '/health'];
        yield 'PROPFIND on an unknown path' => ['PROPFIND', '/nonexistent'];
        yield 'lowercase get' => ['get', '/health'];
    }

    #[DataProvider('methodsNotImplemented')]
    public function testAMethodTheFrameworkDoesNotImplementAnswers501WhateverThePath(string $method, string $path): void
    {
        $this->writeRoutes('<?php
            $router->get("/health", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "check");
        ');

        $response = new Application($this->tmpDir)->run($this->createRequest($method, $path));
        $body     = $this->decodeJsonBody($response);
        $error    = $this->narrowToStringArray($body['error']);

        $this->assertSame(501, $response->getStatusCode());
        $this->assertSame('Not Implemented', $error['message']);
        $this->assertSame('', $response->getHeaderLine('Allow'));
    }

    public function testRouteParametersArePassedToController(): void
    {
        $this->writeRoutes('<?php
            $router->get("/users/{id}", \Sloop\Tests\Unit\Foundation\Stub\UserController::class, "find");
        ');

        $app      = new Application($this->tmpDir);
        $response = $app->run($this->createRequest('GET', '/users/42'));
        $body     = $this->decodeJsonBody($response);
        $data     = $this->narrowToStringArray($body['data']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('42', $data['id']);
    }

    public function testReturns404ForARouteParameterThatIsNotAnInt(): void
    {
        $this->writeRoutes('<?php
            $router->get("/users/{id}", \Sloop\Tests\Unit\Foundation\Stub\UserController::class, "findById");
        ');

        $app      = new Application($this->tmpDir);
        $handler  = $this->captureLog($app);
        $response = $app->run($this->createRequest('GET', '/users/abc'));
        $body     = $this->decodeJsonBody($response);
        $error    = $this->narrowToStringArray($body['error']);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('The route parameter "id" is not a valid int.', $error['message']);
        $this->assertSame([], $handler->getRecords());
    }

    public function testRequestFromGlobalsCarriesUploadedFiles(): void
    {
        $tmpFile = $this->tmpDir . '/upload.bin';
        file_put_contents($tmpFile, 'avatar bytes');

        $response = $this->runWithGlobals(
            ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/upload'],
            ['title' => 'profile'],
            ['avatar' => ['name' => 'me.png', 'type' => 'image/png', 'tmp_name' => $tmpFile, 'error' => UPLOAD_ERR_OK, 'size' => 12]],
        );
        $data     = $this->decodeJsonBody($response)['data'];

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            ['name' => 'me.png', 'error' => UPLOAD_ERR_OK, 'contents' => 'avatar bytes', 'title' => 'profile'],
            $data,
        );
    }

    public function testRequestFromGlobalsLeavesOutAFileFieldLeftEmpty(): void
    {
        $response = $this->runWithGlobals(
            ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/upload'],
            [],
            ['avatar' => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0]],
        );
        $data     = $this->decodeJsonBody($response)['data'];

        $this->assertSame(
            ['name' => null, 'error' => null, 'contents' => null, 'title' => null],
            $data,
        );
    }

    public function testContainerResolvesFormatterInterface(): void
    {
        $app       = new Application($this->tmpDir);
        $formatter = $app->container->get(ResponseFormatterInterface::class);

        $this->assertInstanceOf(ResponseFormatterInterface::class, $formatter);
    }

    public function testRouterStartsEmpty(): void
    {
        $app = new Application($this->tmpDir);

        $this->assertSame([], $app->router->routes);
    }

    public function testControllerReceivesFormatterViaConstructor(): void
    {
        $this->writeRoutes('<?php
            $router->get("/greet", \Sloop\Tests\Unit\Foundation\Stub\GreetController::class, "index");
        ');

        $app      = new Application($this->tmpDir);
        $response = $app->run($this->createRequest('GET', '/greet'));
        $body     = $this->decodeJsonBody($response);
        $data     = $this->narrowToStringArray($body['data']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('hello', $data['message']);
    }

    public function testNonResponseReturnIsAutoWrapped(): void
    {
        $this->writeRoutes('<?php
            $router->get("/raw", \Sloop\Tests\Unit\Foundation\Stub\RawController::class, "data");
        ');

        $app      = new Application($this->tmpDir);
        $response = $app->run($this->createRequest('GET', '/raw'));
        $body     = $this->decodeJsonBody($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['key' => 'value', 'method' => 'GET'], $body['data']);
    }

    public function testMiddlewareIsExecutedThroughDispatcher(): void
    {
        file_put_contents(
            $this->tmpDir . '/config/middleware.php',
            '<?php return [\Sloop\Tests\Unit\Foundation\Stub\XRequestIdMiddleware::class];',
        );
        $this->writeRoutes('<?php
            $router->get("/health", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "check");
        ');

        $app      = new Application($this->tmpDir);
        $response = $app->run($this->createRequest('GET', '/health'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('test-id', $response->getHeaderLine('X-Request-Id'));
    }

    public function testAnEnvironmentOverrideReplacesTheGlobalMiddleware(): void
    {
        $this->writeConfig('middleware.php', '<?php return [\Sloop\Tests\Unit\Foundation\Stub\XOrderMiddleware::class];');
        mkdir($this->tmpDir . '/config/production');
        $this->writeConfig('production/middleware.php', '<?php return [\Sloop\Tests\Unit\Foundation\Stub\XRequestIdMiddleware::class];');
        $this->writeRoutes('<?php
            $router->get("/health", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "check");
        ');

        $original = getenv('APP_ENV');
        putenv('APP_ENV=production');
        try {
            $app = new Application($this->tmpDir);
        } finally {
            putenv($original === false ? 'APP_ENV' : 'APP_ENV=' . $original);
        }
        $response = $app->run($this->createRequest('GET', '/health'));

        $this->assertSame('test-id', $response->getHeaderLine('X-Request-Id'));
        $this->assertFalse($response->hasHeader('X-Order'));
    }

    public function testBootFailsForGlobalMiddlewareSplitIntoADottedFile(): void
    {
        $this->writeConfig('middleware.extra.php', '<?php return [\Sloop\Tests\Unit\Foundation\Stub\XRequestIdMiddleware::class];');

        $e = $this->assertThrows(InvalidConfigException::class, fn () => new Application($this->tmpDir));

        $this->assertSame('Config middleware must be a list of middleware class names without string keys; it has the key extra.', $e->getMessage());
    }

    public function testBootFailsForGlobalMiddlewareSplitNextToAList(): void
    {
        $this->writeConfig('middleware.php', '<?php return [\Sloop\Tests\Unit\Foundation\Stub\XOrderMiddleware::class];');
        $this->writeConfig('middleware.extra.php', '<?php return [\Sloop\Tests\Unit\Foundation\Stub\XRequestIdMiddleware::class];');

        $e = $this->assertThrows(InvalidConfigException::class, fn () => new Application($this->tmpDir));

        $this->assertStringStartsWith('Config middleware is a list, so ', $e->getMessage());
    }

    public function testBootFailsForGlobalMiddlewareThatIsNotAnArray(): void
    {
        $configDir = $this->tmpDir . '/other-config';
        mkdir($configDir);
        mkdir($this->tmpDir . '/no-config-dir');
        Config::load($configDir);

        $e = $this->assertThrows(
            InvalidConfigException::class,
            fn () => Config::withConfig(['middleware' => 'oops'], fn () => new Application($this->tmpDir . '/no-config-dir')),
        );

        $this->assertSame('Config middleware must be a list of middleware class names, string given.', $e->getMessage());
    }

    public function testRouteLevelMiddlewareIsExecuted(): void
    {
        $this->writeRoutes('<?php
            $router->get("/health", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "check")
                ->middleware(\Sloop\Tests\Unit\Foundation\Stub\XRequestIdMiddleware::class);
        ');

        $app      = new Application($this->tmpDir);
        $response = $app->run($this->createRequest('GET', '/health'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('test-id', $response->getHeaderLine('X-Request-Id'));
    }

    public function testRouteGroupMiddlewareIsExecuted(): void
    {
        $this->writeRoutes('<?php
            $router->group(
                ["middleware" => [\Sloop\Tests\Unit\Foundation\Stub\XRequestIdMiddleware::class]],
                function ($router) {
                    $router->get("/health", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "check");
                }
            );
        ');

        $app      = new Application($this->tmpDir);
        $response = $app->run($this->createRequest('GET', '/health'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('test-id', $response->getHeaderLine('X-Request-Id'));
    }

    public function testRefusesAClassTypedParameterNamedLikeARouteParameterOfAGroupPrefix(): void
    {
        $this->writeRoutes('<?php
            $router->group(["prefix" => "/users/{id}"], function ($router) {
                $router->get("/edit", \Sloop\Tests\Unit\Http\Stub\DiController::class, "serviceNamedLikeARouteParameter");
            });
        ');

        $app     = new Application($this->tmpDir);
        $handler = $this->captureLog($app);

        $response = $app->run($this->createRequest('GET', '/users/7/edit'));

        $this->assertSame(500, $response->getStatusCode());
        $exception = $handler->getRecords()[0]->context['exception'] ?? null;
        $this->assertInstanceOf(\LogicException::class, $exception);
        $this->assertSame(
            'Route parameter "id" cannot be passed to ' . DiService::class . ' $id: a parameter of a class type does not read the route; give it another name.',
            $exception->getMessage(),
        );
    }

    public function testRouteWithoutMiddlewareIsNotAffected(): void
    {
        // Routes with no middleware should bypass the route dispatcher entirely
        $this->writeRoutes('<?php
            $router->get("/health", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "check");
        ');

        $app      = new Application($this->tmpDir);
        $response = $app->run($this->createRequest('GET', '/health'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('', $response->getHeaderLine('X-Request-Id'));
    }

    public function testRouteMiddlewareThrowsForInvalidMiddleware(): void
    {
        // HealthController does not implement MiddlewareInterface.
        $this->writeRoutes('<?php
            $router->get("/health", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "check")
                ->middleware(\Sloop\Tests\Unit\Foundation\Stub\HealthController::class);
        ');

        $app     = new Application($this->tmpDir);
        $handler = $this->captureLog($app);

        $response = $app->run($this->createRequest('GET', '/health'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString('Server Error', (string) $response->getBody());
        $this->assertTrue($handler->hasCriticalThatContains(
            'Middleware must implement MiddlewareInterface: ' . HealthController::class,
        ));
        $this->assertInstanceOf(\LogicException::class, $handler->getRecords()[0]->context['exception'] ?? null);
    }

    public function testMultipleRouteMiddlewaresExecuteInRegisteredOrder(): void
    {
        // Route middlewares A and B are registered in that order.
        // MiddlewareDispatcher processes them in FIFO order, so A runs before B.
        // Since each middleware appends its marker after handler->handle() returns,
        // B appears first in the header (inner), then A (outer).
        $this->writeRoutes('<?php
            $router->get("/health", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "check")
                ->middleware(
                    \Sloop\Tests\Unit\Foundation\Stub\XOrderMiddleware::class,
                    \Sloop\Tests\Unit\Foundation\Stub\XOrderMiddlewareB::class,
                );
        ');

        $app      = new Application($this->tmpDir);
        $response = $app->run($this->createRequest('GET', '/health'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('B,A', $response->getHeaderLine('X-Order'));
    }

    public function testGlobalAndRouteMiddlewaresCoexistAndExecute(): void
    {
        // Global middleware runs outermost, route middleware runs inside it.
        file_put_contents(
            $this->tmpDir . '/config/middleware.php',
            '<?php return [\Sloop\Tests\Unit\Foundation\Stub\XRequestIdMiddleware::class];',
        );
        $this->writeRoutes('<?php
            $router->get("/health", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "check")
                ->middleware(\Sloop\Tests\Unit\Foundation\Stub\XOrderMiddleware::class);
        ');

        $app      = new Application($this->tmpDir);
        $response = $app->run($this->createRequest('GET', '/health'));

        $this->assertSame(200, $response->getStatusCode());
        // Both middlewares ran
        $this->assertSame('test-id', $response->getHeaderLine('X-Request-Id'));
        $this->assertSame('A', $response->getHeaderLine('X-Order'));
    }

    public function testResourceRouteMiddlewareIsExecuted(): void
    {
        // resource() registers multiple routes; middleware() on the returned
        // RouteGroup should apply to every route in the group.
        $this->writeRoutes('<?php
            $router->resource("/users", \Sloop\Tests\Unit\Foundation\Stub\UserController::class)
                ->middleware(\Sloop\Tests\Unit\Foundation\Stub\XRequestIdMiddleware::class);
        ');

        $app      = new Application($this->tmpDir);
        $response = $app->run($this->createRequest('GET', '/users/42'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('test-id', $response->getHeaderLine('X-Request-Id'));
    }

    public function testTracingMiddlewareUpdatesTraceContextFromHeader(): void
    {
        file_put_contents(
            $this->tmpDir . '/config/middleware.php',
            '<?php return [\Sloop\Http\Middleware\TracingMiddleware::class];',
        );
        $this->writeRoutes('<?php
            $router->get("/health", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "check");
        ');

        $app     = new Application($this->tmpDir);
        $request = $this->createRequest('GET', '/health')
            ->withHeader('traceparent', '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01');

        $response = $app->run($request);

        $this->assertSame(200, $response->getStatusCode());

        // TraceContext reflects the incoming trace-id
        $context = $app->container->get(TraceContext::class);
        $this->assertInstanceOf(TraceContext::class, $context);
        $this->assertSame('0af7651916cd43dd8448eb211c80319c', $context->traceId);

        // Response propagates a new traceparent with the incoming trace-id
        $this->assertMatchesRegularExpression(
            '/^00-0af7651916cd43dd8448eb211c80319c-[0-9a-f]{16}-01$/',
            $response->getHeaderLine('traceparent'),
        );
    }

    public function testTracingMiddlewareSyncsTraceIdWithLogProcessor(): void
    {
        file_put_contents(
            $this->tmpDir . '/config/middleware.php',
            '<?php return [\Sloop\Http\Middleware\TracingMiddleware::class];',
        );
        $this->writeRoutes('<?php
            $router->get("/health", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "check");
        ');

        $app     = new Application($this->tmpDir);
        $request = $this->createRequest('GET', '/health')
            ->withHeader('traceparent', '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01');

        // Replace all handlers so the captured log does not leak to stderr
        // (the default channel writes to php://stderr, which PHPUnit's strict
        // output mode flags as risky under the Infection test runner).
        $handler = new TestHandler();
        Log::monolog()->setHandlers([$handler]);

        $app->run($request);

        // Log after the request to capture the updated trace-id
        Log::channel()->info('after-request');

        $record = $handler->getRecords()[0];
        $this->assertSame('0af7651916cd43dd8448eb211c80319c', $record->extra['trace_id']);
    }

    public function testTracingMiddlewareGeneratesFreshSpanIdPerRequest(): void
    {
        file_put_contents(
            $this->tmpDir . '/config/middleware.php',
            '<?php return [\Sloop\Http\Middleware\TracingMiddleware::class];',
        );
        $this->writeRoutes('<?php
            $router->get("/health", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "check");
        ');

        $app     = new Application($this->tmpDir);
        $context = $app->container->get(TraceContext::class);
        $this->assertInstanceOf(TraceContext::class, $context);
        $originalSpanId = $context->spanId;

        $app->run($this->createRequest('GET', '/health'));

        // span-id is regenerated by the middleware, not reused from construction
        $this->assertNotSame($originalSpanId, $context->spanId);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $context->spanId);
    }

    public function testTracingMiddlewarePropagatesTracestate(): void
    {
        file_put_contents(
            $this->tmpDir . '/config/middleware.php',
            '<?php return [\Sloop\Http\Middleware\TracingMiddleware::class];',
        );
        $this->writeRoutes('<?php
            $router->get("/health", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "check");
        ');

        $app     = new Application($this->tmpDir);
        $request = $this->createRequest('GET', '/health')
            ->withHeader('traceparent', '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01')
            ->withHeader('tracestate', 'vendor1=value1,vendor2=value2');

        $response = $app->run($request);

        $this->assertSame('vendor1=value1,vendor2=value2', $response->getHeaderLine('tracestate'));
    }

    public function testBootFailsForMiddlewareListedUnderNames(): void
    {
        file_put_contents(
            $this->tmpDir . '/config/middleware.php',
            '<?php return [\Sloop\Tests\Unit\Foundation\Stub\XOrderMiddleware::class, "request_id" => \Sloop\Tests\Unit\Foundation\Stub\XRequestIdMiddleware::class];',
        );

        $e = $this->assertThrows(InvalidConfigException::class, fn () => new Application($this->tmpDir));

        $this->assertSame('Config middleware must be a list of middleware class names without string keys; it has the key request_id.', $e->getMessage());
    }

    public function testGlobalMiddlewareWithGappedIntegerKeysIsExecuted(): void
    {
        file_put_contents(
            $this->tmpDir . '/config/middleware.php',
            '<?php return [2 => \Sloop\Tests\Unit\Foundation\Stub\XRequestIdMiddleware::class];',
        );
        $this->writeRoutes('<?php
            $router->get("/health", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "check");
        ');

        $app      = new Application($this->tmpDir);
        $response = $app->run($this->createRequest('GET', '/health'));

        $this->assertSame('test-id', $response->getHeaderLine('X-Request-Id'));
    }

    public function testConfigJsonOptionsAreInjected(): void
    {
        $this->writeConfig('response.php', '<?php return ["json_options" => JSON_PRETTY_PRINT];');
        $this->writeRoutes('<?php
            $router->get("/health", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "check");
        ');

        $app      = new Application($this->tmpDir);
        $response = $app->run($this->createRequest('GET', '/health'));
        $body     = (string) $response->getBody();

        // JSON_PRETTY_PRINT adds newlines and 4-space indentation
        $this->assertStringContainsString("\n", $body);
        $this->assertStringContainsString('    ', $body);
    }

    public function testConfigJsonOptionsFallsBackWhenResponseConfigIsAbsent(): void
    {
        $this->writeRoutes('<?php
            $router->get("/unicode", \Sloop\Tests\Unit\Foundation\Stub\UnicodeSlashController::class, "show");
        ');

        $app      = new Application($this->tmpDir);
        $response = $app->run($this->createRequest('GET', '/unicode'));
        $body     = (string) $response->getBody();

        $this->assertStringContainsString('"label":"テスト"', $body);
        $this->assertStringContainsString('"path":"a/b"', $body);
    }

    public function testConfigLogDefaultChannelIsInjected(): void
    {
        $this->writeConfig('log.php', '<?php return ["default" => "custom", "channels" => ["custom" => []]];');

        $app     = new Application($this->tmpDir);
        $manager = $app->container->get(LogManager::class);

        $this->assertInstanceOf(LogManager::class, $manager);
        $this->assertSame('custom', $manager->defaultChannel);
    }

    public function testConfigLogChannelsAreInjected(): void
    {
        $this->writeConfig('log.php', '<?php return [
            "default" => "app",
            "channels" => [
                "app" => [
                    "driver" => "stream",
                    "stream" => "php://stderr",
                    "level" => "warning",
                ],
            ],
        ];');

        $app     = new Application($this->tmpDir);
        $manager = $app->container->get(LogManager::class);

        $this->assertInstanceOf(LogManager::class, $manager);

        $handler = $manager->channel('app')->getHandlers()[0];
        $this->assertInstanceOf(StreamHandler::class, $handler);
        $this->assertSame(Level::Warning, $handler->getLevel());
    }

    public function testConfigLogCustomDriverResolvesFactoryFromContainer(): void
    {
        $this->writeConfig(
            'log.php',
            '<?php return [
                "default" => "custom_channel",
                "channels" => [
                    "custom_channel" => [
                        "driver" => "custom",
                        "factory" => \\' . TestChannelFactory::class . '::class,
                    ],
                ],
            ];',
        );

        $app    = new Application($this->tmpDir);
        $logger = $app->container->get(LogManager::class);
        $this->assertInstanceOf(LogManager::class, $logger);

        $channel = $logger->channel('custom_channel');
        $this->assertSame('custom_channel', $channel->getName());
        $this->assertInstanceOf(TestHandler::class, $channel->getHandlers()[0]);
    }

    public function testConfigLogCustomDriverThrowsWhenFactoryDoesNotImplementInterface(): void
    {
        $this->writeConfig(
            'log.php',
            '<?php return [
                "channels" => [
                    "bad" => [
                        "driver" => "custom",
                        "factory" => \\' . InvalidChannelFactory::class . '::class,
                    ],
                ],
            ];',
        );

        $app     = new Application($this->tmpDir);
        $manager = $app->container->get(LogManager::class);
        $this->assertInstanceOf(LogManager::class, $manager);

        $this->expectException(LogConfigException::class);
        $this->expectExceptionMessageIsOrContains('Custom log factory must implement ChannelFactoryInterface: ' . InvalidChannelFactory::class);

        $manager->channel('bad');
    }

    public function testConfigLogCustomDriverThrowsLogConfigExceptionWhenFactoryClassDoesNotExist(): void
    {
        $this->writeConfig(
            'log.php',
            '<?php return [
                "channels" => [
                    "bad" => [
                        "driver" => "custom",
                        "factory" => "App\\\\NoSuchLogFactory",
                    ],
                ],
            ];',
        );

        $app     = new Application($this->tmpDir);
        $manager = $app->container->get(LogManager::class);
        $this->assertInstanceOf(LogManager::class, $manager);

        $thrown = $this->assertThrows(LogConfigException::class, static fn (): Logger => $manager->channel('bad'));

        $this->assertSame('Custom log factory cannot be resolved: App\\NoSuchLogFactory', $thrown->getMessage());
    }

    public function testConfigLogCustomDriverLeavesAnUnresolvableFactoryDependencyToTheContainer(): void
    {
        $this->writeConfig(
            'log.php',
            '<?php return [
                "channels" => [
                    "bad" => [
                        "driver" => "custom",
                        "factory" => \\' . ChannelFactoryWithUnboundDependency::class . '::class,
                    ],
                ],
            ];',
        );

        $app     = new Application($this->tmpDir);
        $manager = $app->container->get(LogManager::class);
        $this->assertInstanceOf(LogManager::class, $manager);

        // The class in the config is right; the binding it needs is missing.
        $this->expectException(ContainerException::class);
        $this->expectExceptionMessageIsOrContains(
            'Cannot resolve ' . ChannelFactoryWithUnboundDependency::class . ': Entry not found: ' . UnboundDependency::class,
        );

        $manager->channel('bad');
    }

    public function testContainerRegistersItself(): void
    {
        $app       = new Application($this->tmpDir);
        $container = $app->container->get(Container::class);

        $this->assertSame($app->container, $container);
    }

    public function testContainerRegistersRouter(): void
    {
        $app    = new Application($this->tmpDir);
        $router = $app->container->get(Router::class);

        $this->assertSame($app->router, $router);
    }

    public function testContainerRegistersApplication(): void
    {
        $app      = new Application($this->tmpDir);
        $resolved = $app->container->get(Application::class);

        $this->assertSame($app, $resolved);
    }

    public function testBootLogInitializesLogger(): void
    {
        new Application($this->tmpDir);

        // Log::monolog() throws RuntimeException if init() was not called
        $this->assertInstanceOf(Logger::class, Log::monolog());
    }

    public function testContainerRegistersTheSystemClock(): void
    {
        $app = new Application($this->tmpDir);

        $a = $app->container->get(ClockInterface::class);
        $b = $app->container->get(ClockInterface::class);

        $this->assertInstanceOf(SystemClock::class, $a);
        $this->assertSame($a, $b);
    }

    public function testContainerRegistersTraceContext(): void
    {
        $app = new Application($this->tmpDir);

        $a = $app->container->get(TraceContext::class);
        $b = $app->container->get(TraceContext::class);

        $this->assertInstanceOf(TraceContext::class, $a);
        $this->assertSame($a, $b);
    }

    public function testFrameworkProcessorsAreRegisteredOnBoot(): void
    {
        new Application($this->tmpDir);

        $processors = Log::monolog()->getProcessors();

        // The 4 framework processors: Trace / Span / ElapsedTime / ExtraContext
        $this->assertCount(4, $processors);
    }

    public function testFrameworkProcessorsInjectTraceInfoIntoLogRecords(): void
    {
        $app     = new Application($this->tmpDir);
        $context = $app->container->get(TraceContext::class);
        $this->assertInstanceOf(TraceContext::class, $context);

        $context->setParent('0af7651916cd43dd8448eb211c80319c', 'b7ad6b7169203331');
        $context->set('user_id', 42);

        $handler = new TestHandler();
        Log::monolog()->setHandlers([$handler]);
        Log::monolog()->info('test');

        $record = $handler->getRecords()[0];
        $this->assertSame('0af7651916cd43dd8448eb211c80319c', $record->extra['trace_id']);
        $this->assertSame($context->spanId, $record->extra['span_id']);
        $this->assertSame(42, $record->extra['user_id']);
        $this->assertArrayHasKey('elapsed_ms', $record->extra);
    }

    public function testFrameworkProcessorsApplyToConfigDefinedChannels(): void
    {
        $this->writeConfig('log.php', '<?php return [
            "default" => "app",
            "channels" => [
                "app" => ["driver" => "stream", "stream" => "php://memory"],
                "audit" => ["driver" => "stream", "stream" => "php://memory"],
            ],
        ];');

        $app     = new Application($this->tmpDir);
        $manager = $app->container->get(LogManager::class);
        $this->assertInstanceOf(LogManager::class, $manager);

        // Each config-defined channel must carry the 4 framework processors
        $this->assertCount(4, $manager->channel('app')->getProcessors());
        $this->assertCount(4, $manager->channel('audit')->getProcessors());
    }

    public function testConfigProcessorsAndFrameworkProcessorsCoexist(): void
    {
        $this->writeConfig('log.php', '<?php return [
            "channels" => [
                "app" => [
                    "driver" => "stream",
                    "stream" => "php://memory",
                    "processors" => ["memory_usage", "memory_peak"],
                ],
            ],
        ];');

        $app     = new Application($this->tmpDir);
        $manager = $app->container->get(LogManager::class);
        $this->assertInstanceOf(LogManager::class, $manager);

        // 4 framework processors + 2 config-declared Monolog processors
        $this->assertCount(6, $manager->channel('app')->getProcessors());
    }

    public function testEmptyTraceContextExtraDoesNotCorruptRecord(): void
    {
        new Application($this->tmpDir);

        $handler = new TestHandler();
        Log::monolog()->setHandlers([$handler]);
        Log::monolog()->info('test', ['ctx' => 'value']);

        $record = $handler->getRecords()[0];
        $this->assertSame(['ctx' => 'value'], $record->context);
    }

    public function testDispatchRouteThrowsForNonObjectController(): void
    {
        $this->writeRoutes('<?php
            $router->get("/test", "NonObjectController", "index");
        ');

        $app = new Application($this->tmpDir);
        $app->container->instance('NonObjectController', 'not an object');
        $handler = $this->captureLog($app);

        $response = $app->run($this->createRequest('GET', '/test'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString('Server Error', (string) $response->getBody());
        $this->assertTrue($handler->hasCriticalThatContains(
            'Controller must be an object: NonObjectController',
        ));
        $this->assertInstanceOf(\LogicException::class, $handler->getRecords()[0]->context['exception'] ?? null);
    }

    public function testBuildMiddlewareDispatcherThrowsForInvalidMiddleware(): void
    {
        // HealthController does not implement MiddlewareInterface.
        file_put_contents(
            $this->tmpDir . '/config/middleware.php',
            '<?php return [\Sloop\Tests\Unit\Foundation\Stub\HealthController::class];',
        );

        $app     = new Application($this->tmpDir);
        $handler = $this->captureLog($app);

        $response = $app->run($this->createRequest('GET', '/anything'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString('Server Error', (string) $response->getBody());
        $this->assertTrue($handler->hasCriticalThatContains(
            'Middleware must implement MiddlewareInterface: ' . HealthController::class,
        ));
        $this->assertInstanceOf(InvalidConfigException::class, $handler->getRecords()[0]->context['exception'] ?? null);
    }

    public function testBuildMiddlewareDispatcherThrowsAConfigErrorForAnUnresolvableMiddleware(): void
    {
        file_put_contents(
            $this->tmpDir . '/config/middleware.php',
            '<?php return ["App\\\\NoSuchMiddleware"];',
        );

        $app     = new Application($this->tmpDir);
        $handler = $this->captureLog($app);

        $response = $app->run($this->createRequest('GET', '/anything'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString('Server Error', (string) $response->getBody());
        $this->assertTrue($handler->hasCriticalThatContains(
            'Middleware in the middleware config cannot be resolved: App\\NoSuchMiddleware',
        ));
        $this->assertInstanceOf(InvalidConfigException::class, $handler->getRecords()[0]->context['exception'] ?? null);
    }

    public function testBuildMiddlewareDispatcherLeavesAnUnresolvableMiddlewareDependencyToTheContainer(): void
    {
        file_put_contents(
            $this->tmpDir . '/config/middleware.php',
            '<?php return [\\' . MiddlewareWithUnboundDependency::class . '::class];',
        );

        $app     = new Application($this->tmpDir);
        $handler = $this->captureLog($app);

        $response = $app->run($this->createRequest('GET', '/anything'));

        // The class in the config is right; the binding it needs is missing.
        $this->assertSame(500, $response->getStatusCode());
        $exception = $handler->getRecords()[0]->context['exception'] ?? null;
        $this->assertInstanceOf(ContainerException::class, $exception);
        $this->assertSame(
            'Cannot resolve ' . MiddlewareWithUnboundDependency::class . ': Entry not found: ' . UnboundDependency::class,
            $exception->getMessage(),
        );
    }

    public function testAMissingActionMethodIsALogicException(): void
    {
        // Route to a non-existent action method. The route is code, so the
        // \ReflectionException is wrapped into a \LogicException; the error
        // boundary in run() then logs it and returns a generic 500 without
        // leaking Reflection internals.
        $this->writeRoutes('<?php
            $router->get("/test", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "nonExistentMethod");
        ');

        $app     = new Application($this->tmpDir);
        $handler = $this->captureLog($app);

        $response = $app->run($this->createRequest('GET', '/test'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString('Server Error', (string) $response->getBody());
        // The underlying reflection message must survive the wrapping, in that
        // order: the prefix alone would not tell an operator which action failed.
        // Matched by shape rather than by PHP's exact ReflectionException
        // wording, which this test does not own.
        $this->assertTrue($handler->hasCriticalThatMatches('/Failed to reflect controller action: \S/'));
        $this->assertTrue($handler->hasCriticalThatContains('nonExistentMethod'));
        $exception = $handler->getRecords()[0]->context['exception'] ?? null;
        $this->assertInstanceOf(\LogicException::class, $exception);
        $this->assertInstanceOf(\ReflectionException::class, $exception->getPrevious());
    }

    public function testAReflectionExceptionThrownByTheActionIsNotWrapped(): void
    {
        $this->writeRoutes('<?php
            $router->get("/test", \Sloop\Tests\Unit\Foundation\Stub\ThrowingController::class, "reflection");
        ');

        $app     = new Application($this->tmpDir);
        $handler = $this->captureLog($app);

        $response = $app->run($this->createRequest('GET', '/test'));

        $this->assertSame(500, $response->getStatusCode());
        $exception = $handler->getRecords()[0]->context['exception'] ?? null;
        $this->assertInstanceOf(\ReflectionException::class, $exception);
        $this->assertSame('thrown by the action', $exception->getMessage());
    }

    public function testAReflectionExceptionThrownByARouteMiddlewareIsNotWrapped(): void
    {
        $this->writeRoutes('<?php
            $router->get("/test", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "check")
                ->middleware(\Sloop\Tests\Unit\Foundation\Stub\ReflectionThrowingMiddleware::class);
        ');

        $app     = new Application($this->tmpDir);
        $handler = $this->captureLog($app);

        $response = $app->run($this->createRequest('GET', '/test'));

        $this->assertSame(500, $response->getStatusCode());
        $exception = $handler->getRecords()[0]->context['exception'] ?? null;
        $this->assertInstanceOf(\ReflectionException::class, $exception);
        $this->assertSame('thrown by the middleware', $exception->getMessage());
    }

    public function testAMissingActionMethodBehindARouteMiddlewareIsALogicException(): void
    {
        // Even when the route is wrapped by a middleware dispatcher, the
        // missing action method surfaces as the same \LogicException.
        $this->writeRoutes('<?php
            $router->get("/test", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "nonExistentMethod")
                ->middleware(\Sloop\Tests\Unit\Foundation\Stub\XRequestIdMiddleware::class);
        ');

        $app     = new Application($this->tmpDir);
        $handler = $this->captureLog($app);

        $response = $app->run($this->createRequest('GET', '/test'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString('Server Error', (string) $response->getBody());
        // The underlying reflection message must survive the wrapping, in that
        // order: the prefix alone would not tell an operator which action failed.
        // Matched by shape rather than by PHP's exact ReflectionException
        // wording, which this test does not own.
        $this->assertTrue($handler->hasCriticalThatMatches('/Failed to reflect controller action: \S/'));
        $this->assertTrue($handler->hasCriticalThatContains('nonExistentMethod'));
        $this->assertInstanceOf(\LogicException::class, $handler->getRecords()[0]->context['exception'] ?? null);
    }

    public function testDomainExceptionMessageAndStatusAreExposedToTheClient(): void
    {
        // DomainException carries a client-caused message and its own HTTP
        // status (422 by default), so the boundary passes both through.
        $this->writeRoutes('<?php
            $router->get("/order", \Sloop\Tests\Unit\Foundation\Stub\ThrowingController::class, "domain");
        ');

        $app     = new Application($this->tmpDir);
        $handler = $this->captureLog($app);

        $response = $app->run($this->createRequest('GET', '/order'));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('Order already shipped', (string) $response->getBody());
        $this->assertTrue($handler->hasWarningThatContains('Order already shipped'));
    }

    public function testAMessageThatIsNotUtf8KeepsTheStatusOfTheException(): void
    {
        // JSON cannot carry the byte, so the response would become a 500 for
        // the failed encoding unless the message is repaired first.
        $this->writeRoutes('<?php
            $router->get("/file", \Sloop\Tests\Unit\Foundation\Stub\ThrowingController::class, "brokenText");
        ');

        $app     = new Application($this->tmpDir);
        $handler = $this->captureLog($app);

        $response = $app->run($this->createRequest('GET', '/file'));

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(
            ['error' => ['message' => "ファイルがありません: \u{FFFD}.txt", 'status' => 409]],
            $this->decodeJsonBody($response),
        );
        $this->assertCount(1, $handler->getRecords());
    }

    public function testAMessageThatIsNotUtf8FromAGlobalMiddlewareIsStillAnswered(): void
    {
        file_put_contents(
            $this->tmpDir . '/config/middleware.php',
            '<?php return [\Sloop\Tests\Unit\Foundation\Stub\BrokenTextMiddleware::class];',
        );

        $app = new Application($this->tmpDir);
        $this->captureLog($app);

        $response = $app->run($this->createRequest('GET', '/file'));

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(
            ['error' => ['message' => "ファイルがありません: \u{FFFD}.txt", 'status' => 409]],
            $this->decodeJsonBody($response),
        );
    }

    public function testGenericExceptionMessageIsNotExposedToTheClient(): void
    {
        // Non-Domain exception messages may embed internals (failed SQL,
        // file paths); the boundary logs them but responds with a generic body.
        $this->writeRoutes('<?php
            $router->get("/boom", \Sloop\Tests\Unit\Foundation\Stub\ThrowingController::class, "generic");
        ');

        $app     = new Application($this->tmpDir);
        $handler = $this->captureLog($app);

        $response = $app->run($this->createRequest('GET', '/boom'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringNotContainsString('secret internal detail', (string) $response->getBody());
        $this->assertStringContainsString('Server Error', (string) $response->getBody());
        $this->assertTrue($handler->hasCriticalThatContains('secret internal detail'));
    }

    public function testErrorResponsePassesBackThroughGlobalMiddleware(): void
    {
        // The error boundary lives in handle() (the final handler), so an
        // error response must still travel back through the global middleware
        // stack and receive its headers.
        file_put_contents(
            $this->tmpDir . '/config/middleware.php',
            '<?php return [\Sloop\Tests\Unit\Foundation\Stub\XRequestIdMiddleware::class];',
        );
        $this->writeRoutes('<?php
            $router->get("/boom", \Sloop\Tests\Unit\Foundation\Stub\ThrowingController::class, "generic");
        ');

        $app = new Application($this->tmpDir);
        $this->captureLog($app);

        $response = $app->run($this->createRequest('GET', '/boom'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('test-id', $response->getHeaderLine('X-Request-Id'));
    }

    public function testJsonBodyReachesTheController(): void
    {
        $request = $this->jsonRequest('{"name":"Alice"}');

        $response = new Application($this->tmpDir)->run($request);
        $data     = $this->decodeJsonBody($response)['data'];

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['json' => 'Alice', 'post' => 'Alice', 'input' => 'Alice'], $data);
    }

    public function testNonStringJsonValueReadAsAStringIsA400ThatPassesBackThroughGlobalMiddleware(): void
    {
        file_put_contents(
            $this->tmpDir . '/config/middleware.php',
            '<?php return [\Sloop\Tests\Unit\Foundation\Stub\XRequestIdMiddleware::class];',
        );
        $request = $this->jsonRequest('{"name":42}');

        $app     = new Application($this->tmpDir);
        $handler = $this->captureLog($app);

        $response = $app->run($request);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('The request value \"name\" must be a string.', (string) $response->getBody());
        $this->assertTrue($handler->hasWarningThatContains('The request value "name" must be a string.'));
        $this->assertSame('test-id', $response->getHeaderLine('X-Request-Id'));
    }

    public function testArrayInTheQueryReadAsAStringIsA400(): void
    {
        $request = $this->jsonRequest('{}')->withQueryParams(['name' => ['x']]);

        $app = new Application($this->tmpDir);
        $this->captureLog($app);

        $response = $app->run($request);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('The request value \"name\" must be a string.', (string) $response->getBody());
    }

    public function testJsonIntegerBeyondIntRangeReachesPostAsAString(): void
    {
        $request = $this->jsonRequest('{"name":12345678901234567890}');

        $response = new Application($this->tmpDir)->run($request);
        $data     = $this->decodeJsonBody($response)['data'];

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            ['json' => '12345678901234567890', 'post' => '12345678901234567890', 'input' => '12345678901234567890'],
            $data,
        );
    }

    public function testMalformedJsonBodyIsA400ThatPassesBackThroughGlobalMiddleware(): void
    {
        file_put_contents(
            $this->tmpDir . '/config/middleware.php',
            '<?php return [\Sloop\Tests\Unit\Foundation\Stub\XRequestIdMiddleware::class];',
        );
        $request = $this->jsonRequest('{"name":');

        $app     = new Application($this->tmpDir);
        $handler = $this->captureLog($app);

        $response = $app->run($request);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('The request body is not valid JSON.', (string) $response->getBody());
        $this->assertSame('test-id', $response->getHeaderLine('X-Request-Id'));
        $this->assertSame([], $handler->getRecords());
    }

    public function testMalformedJsonBodyIsA400EvenWithoutAMatchingRoute(): void
    {
        $request = JsonBody::parse(
            new ServerRequest('POST', new Uri('/nowhere'), ['Content-Type' => 'application/json'], '"x"'),
        );

        $app = new Application($this->tmpDir);
        $this->captureLog($app);

        $this->assertSame(400, $app->handle($request)->getStatusCode());
    }

    public function testFormBodyPhpRefusedToReadIsA400ThatPassesBackThroughGlobalMiddleware(): void
    {
        file_put_contents(
            $this->tmpDir . '/config/middleware.php',
            '<?php return [\Sloop\Tests\Unit\Foundation\Stub\XRequestIdMiddleware::class];',
        );
        $request = FormBody::parse(
            new ServerRequest('PUT', new Uri('/nowhere'), ['Content-Type' => 'multipart/form-data']),
            static function (): never {
                throw new \RequestParseBodyException('Missing boundary in multipart/form-data POST data');
            },
            1_048_576,
        );

        $app     = new Application($this->tmpDir);
        $handler = $this->captureLog($app);

        $response = $app->run($request);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('The request body could not be read as form data.', (string) $response->getBody());
        $this->assertSame('test-id', $response->getHeaderLine('X-Request-Id'));
        $this->assertSame([], $handler->getRecords());
    }

    public function testRouteMiddlewareRequestMutationIsVisibleToController(): void
    {
        // Route middleware mutates the PSR-7 request (withAttribute); the
        // controller's Sloop Request wraps the mutated instance — matching
        // the behavior of global middleware.
        $this->writeRoutes('<?php
            $router->get("/echo", \Sloop\Tests\Unit\Foundation\Stub\AttributeEchoController::class, "show")
                ->middleware(\Sloop\Tests\Unit\Foundation\Stub\AttributeInjectingMiddleware::class);
        ');

        $app      = new Application($this->tmpDir);
        $response = $app->run($this->createRequest('GET', '/echo'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('from-middleware', (string) $response->getBody());
    }

    public function testBrokenLogConfigStillYieldsErrorResponse(): void
    {
        // The ExceptionHandler resolves its log channel lazily, so a custom
        // factory that cannot be resolved first surfaces while handling
        // another exception. The boundary must still produce a 500 instead
        // of crashing.
        $this->writeConfig('log.php', '<?php return [
            "default"  => "app",
            "channels" => ["app" => ["driver" => "custom", "factory" => "App\\\\NoSuchLogFactory"]],
        ];');
        $this->writeRoutes('<?php
            $router->get("/boom", \Sloop\Tests\Unit\Foundation\Stub\ThrowingController::class, "generic");
        ');

        $app      = new Application($this->tmpDir);
        $response = $app->run($this->createRequest('GET', '/boom'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString('Server Error', (string) $response->getBody());
    }

    public function testConnectionManagerIsRegisteredAsSingleton(): void
    {
        $app = new Application($this->tmpDir);

        $first  = $app->container->get(ConnectionManager::class);
        $second = $app->container->get(ConnectionManager::class);

        $this->assertSame($first, $second);
    }

    public function testConnectionFactoryIsRegisteredAsSingleton(): void
    {
        $app = new Application($this->tmpDir);

        $first  = $app->container->get(ConnectionFactory::class);
        $second = $app->container->get(ConnectionFactory::class);

        $this->assertSame($first, $second);
    }

    public function testConnectionFactoryDefaultsToPdoConnectionFactory(): void
    {
        $app = new Application($this->tmpDir);

        $factory = $app->container->get(ConnectionFactory::class);

        $this->assertInstanceOf(PdoConnectionFactory::class, $factory);
    }

    public function testConnectionManagerUsesOverriddenConnectionFactoryBinding(): void
    {
        $this->writeConfig('database.php', '<?php return [
            "default" => "primary",
            "connections" => [
                "primary" => [
                    "driver"   => "mysql",
                    "host"     => "localhost",
                    "database" => "app",
                ],
            ],
        ];');

        $app = new Application($this->tmpDir);

        $customFactory = new class () implements ConnectionFactory {
            public function make(ValidatedConfig $config, string $name, bool $persistent): Connection
            {
                throw new \LogicException('custom factory was used');
            }
        };
        $app->container->instance(ConnectionFactory::class, $customFactory);

        $manager = $app->container->get(ConnectionManager::class);
        $this->assertInstanceOf(ConnectionManager::class, $manager);

        $e = $this->assertThrows(\LogicException::class, static fn () => $manager->connection());
        $this->assertSame('custom factory was used', $e->getMessage());
    }

    public function testRunThrowsALogicExceptionWhenTheFormatterBindingIsNotAFormatter(): void
    {
        // The error boundary itself needs the formatter, so this one reaches the caller of run().
        $this->writeRoutes('<?php
            $router->get("/test", \Sloop\Tests\Unit\Foundation\Stub\HealthController::class, "check");
        ');

        $app = new Application($this->tmpDir);
        $app->container->instance(ResponseFormatterInterface::class, new \stdClass());
        $this->captureLog($app);

        $e = $this->assertThrows(\LogicException::class, fn () => $app->run($this->createRequest('GET', '/test')));
        $this->assertSame('Failed to resolve ResponseFormatterInterface from container.', $e->getMessage());
    }

    public function testConnectionManagerThrowsWhenConnectionFactoryBindingIsInvalid(): void
    {
        $app = new Application($this->tmpDir);

        $app->container->instance(ConnectionFactory::class, new \stdClass());

        $e = $this->assertThrows(\LogicException::class, static fn () => $app->container->get(ConnectionManager::class));
        $this->assertSame(
            'Container binding for ' . ConnectionFactory::class . ' must implement ConnectionFactory.',
            $e->getMessage(),
        );
    }

    public function testReplicaSelectorRegistryIsRegisteredAsSingleton(): void
    {
        $app = new Application($this->tmpDir);

        $first  = $app->container->get(ReplicaSelectorRegistry::class);
        $second = $app->container->get(ReplicaSelectorRegistry::class);

        $this->assertSame($first, $second);
    }

    public function testReplicaSelectorRegistryMapsRandomToRandomReplicaSelector(): void
    {
        $app = new Application($this->tmpDir);

        $registry = $app->container->get(ReplicaSelectorRegistry::class);

        $this->assertInstanceOf(ReplicaSelectorRegistry::class, $registry);
        $this->assertInstanceOf(RandomReplicaSelector::class, $registry->get('random'));
    }

    public function testDeadReplicaCacheIsRegisteredAsSingleton(): void
    {
        $app = new Application($this->tmpDir);

        $first  = $app->container->get(DeadReplicaCache::class);
        $second = $app->container->get(DeadReplicaCache::class);

        $this->assertSame($first, $second);
    }

    public function testDeadReplicaCacheDefaultsToConcreteImplementation(): void
    {
        // Resolves to ApcuDeadReplicaCache when ext-apcu is enabled and
        // apc.enable_cli=1, otherwise InMemoryDeadReplicaCache. Asserting the
        // interface alone would pass no matter which branch was taken, so the
        // expected class is derived from the same availability check.
        $app = new Application($this->tmpDir);

        $cache = $app->container->get(DeadReplicaCache::class);

        $expected = ApcuDeadReplicaCache::isAvailable()
            ? ApcuDeadReplicaCache::class
            : InMemoryDeadReplicaCache::class;
        $this->assertInstanceOf($expected, $cache);
    }

    public function testConnectionManagerThrowsWhenReplicaSelectorRegistryBindingIsInvalid(): void
    {
        $app = new Application($this->tmpDir);

        $app->container->instance(ReplicaSelectorRegistry::class, new \stdClass());

        $e = $this->assertThrows(\LogicException::class, static fn () => $app->container->get(ConnectionManager::class));
        $this->assertSame(
            'Container binding for ' . ReplicaSelectorRegistry::class . ' must be a ReplicaSelectorRegistry.',
            $e->getMessage(),
        );
    }

    public function testConnectionManagerThrowsWhenDeadReplicaCacheBindingIsInvalid(): void
    {
        $app = new Application($this->tmpDir);

        $app->container->instance(DeadReplicaCache::class, new \stdClass());

        $e = $this->assertThrows(\LogicException::class, static fn () => $app->container->get(ConnectionManager::class));
        $this->assertSame(
            'Container binding for ' . DeadReplicaCache::class . ' must implement DeadReplicaCache.',
            $e->getMessage(),
        );
    }

    public function testConnectionManagerThrowsWhenLogManagerBindingIsInvalid(): void
    {
        $app = new Application($this->tmpDir);

        $app->container->instance(LogManager::class, new \stdClass());

        $e = $this->assertThrows(\LogicException::class, static fn () => $app->container->get(ConnectionManager::class));
        $this->assertSame(
            'Container binding for ' . LogManager::class . ' must be a LogManager.',
            $e->getMessage(),
        );
    }

    public function testConnectionManagerLoggerIsBoundToDatabaseChannel(): void
    {
        $this->writeConfig('database.php', '<?php return [
            "default" => "primary",
            "connections" => [
                "primary" => [
                    "driver"   => "mysql",
                    "host"     => "localhost",
                    "database" => "app",
                ],
            ],
        ];');

        $app = new Application($this->tmpDir);

        // Pre-register a TestHandler-backed Logger on the `database` channel
        // before ConnectionManager is first resolved. The container's singleton
        // closure runs on first resolve and reads channel('database') from
        // LogManager at that point — so the addChannel call has to happen here.
        $handler    = new TestHandler();
        $logManager = $app->container->get(LogManager::class);
        $this->assertInstanceOf(LogManager::class, $logManager);
        $logManager->addChannel('database', new Logger('database', [$handler]));

        // Custom factory: returns a real sqlite-backed Connection so query()
        // failures travel through the logging path that the manager wires up.
        $customFactory = new class () implements ConnectionFactory {
            public function make(ValidatedConfig $config, string $name, bool $persistent): Connection
            {
                return new Connection(new \PDO('sqlite::memory:'), $name);
            }
        };
        $app->container->instance(ConnectionFactory::class, $customFactory);

        $manager = $app->container->get(ConnectionManager::class);
        $this->assertInstanceOf(ConnectionManager::class, $manager);

        // expected — failure log should land on the database channel
        $this->assertThrows(QueryException::class, static fn () => $manager->connection()->query('NOT VALID SQL'));

        // Error landing on the `database` channel proves Application::createConnectionManager
        // resolved LogManager and passed channel('database') down to the manager,
        // which in turn injected it into the Connection it built.
        $this->assertTrue($handler->hasErrorRecords());
    }

    public function testConnectionManagerUsesSelectorFromReplicaSelectorRegistry(): void
    {
        $this->writeConfig('database.php', '<?php return [
            "default" => "primary",
            "connections" => [
                "primary" => [
                    "driver"       => "mysql",
                    "host"         => "primary.internal",
                    "database"     => "app",
                    "read"         => [["host" => "replica.internal"]],
                    "health_check" => false,
                ],
            ],
        ];');

        $app = new Application($this->tmpDir);

        $customSelector = new class () implements ReplicaSelector {
            public bool $invoked = false;

            public function pick(array $candidates): int
            {
                $this->invoked = true;

                return 0;
            }
        };
        $app->container->instance(
            ReplicaSelectorRegistry::class,
            new ReplicaSelectorRegistry(['random' => $customSelector]),
        );

        // Replica route requires a Connection from the factory; override with a stub
        // that hands back a SQLite-backed Connection so the route runs to completion.
        $stubConnection = new Connection(new \PDO('sqlite::memory:'), 'replica');
        $customFactory  = new readonly class ($stubConnection) implements ConnectionFactory {
            public function __construct(private Connection $stubConnection)
            {
            }

            public function make(ValidatedConfig $config, string $name, bool $persistent): Connection
            {
                return $this->stubConnection;
            }
        };
        $app->container->instance(ConnectionFactory::class, $customFactory);

        $manager = $app->container->get(ConnectionManager::class);
        $this->assertInstanceOf(ConnectionManager::class, $manager);
        $manager->connection(writable: false);

        $this->assertTrue($customSelector->invoked);
    }

    public function testConnectionManagerUsesOverriddenDeadReplicaCacheBinding(): void
    {
        $this->writeConfig('database.php', '<?php return [
            "default" => "primary",
            "connections" => [
                "primary" => [
                    "driver"       => "mysql",
                    "host"         => "primary.internal",
                    "database"     => "app",
                    "read"         => [["host" => "replica.internal"]],
                    "health_check" => false,
                ],
            ],
        ];');

        $app = new Application($this->tmpDir);

        $customCache = new class () implements DeadReplicaCache {
            public bool $isDeadInvoked = false;

            public function isDead(string $host, int $port, string $pool): bool
            {
                $this->isDeadInvoked = true;

                return false;
            }

            public function markServerDead(string $host, int $port, int $ttlSeconds): void
            {
            }

            public function markPoolDead(string $host, int $port, string $pool, int $ttlSeconds): void
            {
            }
        };
        $app->container->instance(DeadReplicaCache::class, $customCache);

        $stubConnection = new Connection(new \PDO('sqlite::memory:'), 'replica');
        $customFactory  = new readonly class ($stubConnection) implements ConnectionFactory {
            public function __construct(private Connection $stubConnection)
            {
            }

            public function make(ValidatedConfig $config, string $name, bool $persistent): Connection
            {
                return $this->stubConnection;
            }
        };
        $app->container->instance(ConnectionFactory::class, $customFactory);

        $manager = $app->container->get(ConnectionManager::class);
        $this->assertInstanceOf(ConnectionManager::class, $manager);
        $manager->connection(writable: false);

        $this->assertTrue($customCache->isDeadInvoked);
    }

    public function testConfigDatabaseDefaultIsInjected(): void
    {
        $this->writeConfig('database.php', '<?php return [
            "default" => "secondary",
            "connections" => [
                "primary" => [
                    "driver"   => "mysql",
                    "host"     => "localhost",
                    "database" => "primary_db",
                ],
                "secondary" => [
                    "driver"   => "mysql",
                    "host"     => "localhost",
                    "database" => "secondary_db",
                ],
            ],
        ];');

        $app = new Application($this->tmpDir);

        $factory = new class () implements ConnectionFactory {
            public ?string $name = null;

            public ?string $database = null;

            public function make(ValidatedConfig $config, string $name, bool $persistent): Connection
            {
                $this->name     = $name;
                $this->database = $config->database;

                throw new \LogicException('recorded');
            }
        };
        $app->container->instance(ConnectionFactory::class, $factory);

        $manager = $app->container->get(ConnectionManager::class);
        $this->assertInstanceOf(ConnectionManager::class, $manager);
        $this->assertThrows(\LogicException::class, static fn () => $manager->connection());

        $this->assertSame('secondary', $factory->name);
    }

    public function testConfigDatabaseConnectionsAreInjected(): void
    {
        $this->writeConfig('database.php', '<?php return [
            "default" => "primary",
            "connections" => [
                "primary" => [
                    "driver"   => "mysql",
                    "host"     => "localhost",
                    "database" => "primary_db",
                ],
            ],
        ];');

        $app = new Application($this->tmpDir);

        $factory = new class () implements ConnectionFactory {
            public ?string $name = null;

            public ?string $database = null;

            public function make(ValidatedConfig $config, string $name, bool $persistent): Connection
            {
                $this->name     = $name;
                $this->database = $config->database;

                throw new \LogicException('recorded');
            }
        };
        $app->container->instance(ConnectionFactory::class, $factory);

        $manager = $app->container->get(ConnectionManager::class);
        $this->assertInstanceOf(ConnectionManager::class, $manager);
        $this->assertThrows(\LogicException::class, static fn () => $manager->connection());

        $this->assertSame('primary_db', $factory->database);
    }

    public function testConfigDatabaseFallsBackWhenConfigNotLoaded(): void
    {
        // Remove config directory before Application boot so Config::load() is skipped.
        rmdir($this->tmpDir . '/config');

        $app     = new Application($this->tmpDir);
        $manager = $app->container->get(ConnectionManager::class);
        $this->assertInstanceOf(ConnectionManager::class, $manager);

        // Config::isLoaded() is false → defaultName='' and configs=[].
        $e = $this->assertThrows(DatabaseConfigException::class, static fn () => $manager->connection());
        $this->assertSame(
            'Database connection [] is not defined.',
            $e->getMessage(),
        );
    }

    public function testConfigDatabaseFallsBackWhenKeysAreMissing(): void
    {
        $this->writeConfig('database.php', '<?php return [];');

        $app     = new Application($this->tmpDir);
        $manager = $app->container->get(ConnectionManager::class);
        $this->assertInstanceOf(ConnectionManager::class, $manager);

        // database.default and database.connections are both undefined.
        // Config::get returns null, which is treated as not written: the
        // default name stays '' and the connections empty.
        $e = $this->assertThrows(DatabaseConfigException::class, static fn () => $manager->connection());
        $this->assertSame(
            'Database connection [] is not defined.',
            $e->getMessage(),
        );
    }

    public function testAnExceptionHandlerEntryThatIsNotOneFallsBackToTheStatusOfTheException(): void
    {
        $this->writeRoutes('<?php
            $router->get("/boom", \Sloop\Tests\Unit\Foundation\Stub\ThrowingController::class, "generic");
        ');
        $app = new Application($this->tmpDir);
        $app->container->instance(ExceptionHandler::class, new class () {
            public function handle(\Throwable $e): int
            {
                return 418;
            }
        });

        $response = $app->run($this->createRequest('GET', '/boom'));

        $this->assertSame(500, $response->getStatusCode());
    }

    public function testTheExceptionHandlerSingletonRefusesALogManagerEntryThatIsNotOne(): void
    {
        $app = new Application($this->tmpDir);
        $app->container->instance(LogManager::class, new class () {
            public function channel(): LoggerInterface
            {
                return new NullLogger();
            }
        });

        $e = $this->assertThrows(
            \LogicException::class,
            static fn (): mixed => $app->container->get(ExceptionHandler::class),
        );

        $this->assertSame(\LogicException::class, $e::class);
        $this->assertSame('Failed to resolve LogManager from container.', $e->getMessage());
    }
}
