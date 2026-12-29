<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Testing;

use Countable;
use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use LogicException;
use Monolog\Handler\NullHandler;
use Monolog\Handler\TestHandler;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\AfterClass;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use ReflectionMethod;
use ReflectionProperty;
use Sloop\Clock\FrozenClock;
use Sloop\Clock\SystemClock;
use Sloop\Config\Config;
use Sloop\Container\EntryNotFoundException;
use Sloop\Foundation\Application;
use Sloop\Foundation\Path;
use Sloop\Http\Middleware\CsrfMiddleware;
use Sloop\Log\Log;
use Sloop\Support\Env;
use Sloop\Testing\TestCase;
use Sloop\Testing\TestResponse;
use Sloop\Tests\Support\ThrowsAssertions;
use Sloop\Tests\Unit\Testing\Stub\EchoController;
use stdClass;
use WeakReference;

final class TestCaseTest extends TestCase
{
    use ThrowsAssertions;

    private string $directory = '';

    private string|false $environmentBefore = false;

    private string $environment = 'testing';

    /**
     * @var list<string>
     */
    private array $hooks = [];

    #[Before]
    protected function noteBefore(): void
    {
        $this->hooks[] = isset($this->app) ? 'before' : 'before without the application';
    }

    // Deliberately no parent::setUp().
    protected function setUp(): void
    {
        $this->hooks[] = isset($this->app) ? 'setUp' : 'setUp without the application';
    }

    protected function tearDown(): void
    {
        $this->assertNotSame('', $this->request('GET', '/year')->psrResponse()->getBody()->getContents());
    }

    #[After]
    protected function removeApplicationDirectory(): void
    {
        // Throws when the application is already gone.
        $this->assertSame(1024, $this->app->maxBodySize);

        putenv($this->environmentBefore === false ? 'APP_ENV' : 'APP_ENV=' . $this->environmentBefore);
        foreach (['/config/security.php', '/config/middleware.php', '/lang/en/validation.php', '/routes/api.php'] as $file) {
            unlink($this->directory . $file);
        }
        rmdir($this->directory . '/config');
        rmdir($this->directory . '/lang/en');
        rmdir($this->directory . '/lang');
        rmdir($this->directory . '/routes');
        rmdir($this->directory);
    }

    protected function createApplication(): Application
    {
        if ($this->directory === '') {
            $this->directory = sys_get_temp_dir() . '/sloop_testing_' . bin2hex(random_bytes(8));
            mkdir($this->directory . '/config', 0o777, true);
            mkdir($this->directory . '/lang/en', 0o777, true);
            mkdir($this->directory . '/routes');
            file_put_contents($this->directory . '/lang/en/validation.php', '<?php return ["required" => "Needed."];');
            file_put_contents($this->directory . '/config/security.php', "<?php return ['max_body_size' => 1024];");
            file_put_contents($this->directory . '/config/middleware.php', '<?php return [\\' . CsrfMiddleware::class . '::class];');
            file_put_contents($this->directory . '/routes/api.php', '<?php
                foreach (["get", "post", "put", "patch", "delete"] as $method) {
                    $router->$method("/echo", \\' . EchoController::class . '::class, "show");
                }
                $router->get("/year", \\' . EchoController::class . '::class, "year");
                $router->get("/fail", \\' . EchoController::class . '::class, "fail");');
            $this->environmentBefore = getenv('APP_ENV');
        }
        putenv($this->environment === '' ? 'APP_ENV' : 'APP_ENV=' . $this->environment);

        $application = new Application($this->directory);
        $application->container->instance('text', 'not an object');

        return $application;
    }

    /**
     * Send a request CsrfMiddleware lets through.
     *
     * @param  array<array-key, mixed>|null $json
     * @param  array<array-key, mixed>|null $form
     * @param  array<string, string>        $headers
     * @return array<array-key, mixed>
     */
    private function echoed(string $method, ?array $json = null, ?array $form = null, ?string $body = null, array $headers = []): array
    {
        return $this->request($method, '/echo?q=1', $json, $form, $body, ['Sec-Fetch-Site' => 'same-origin', ...$headers])
            ->assertStatus(200)
            ->assertJsonPath('query', ['q' => '1'])
            ->json();
    }

    public function testApplicationIsReadyInEveryOtherHook(): void
    {
        $this->assertSame(['before', 'setUp'], $this->hooks);
    }

    public function testJsonKeepsTheTypesOfItsValues(): void
    {
        $values = ['s' => 'a', 't' => true, 'i' => 1, 'f' => 1.0, 'n' => null, 'list' => [['x' => 1]]];

        foreach (['POST', 'GET'] as $method) {
            $echoed = $this->echoed($method, json: $values);

            $this->assertSame($values, $echoed['body']);
            $this->assertSame('application/json', $echoed['type']);
        }
    }

    public function testEmptyJsonIsSentAsAnEmptyList(): void
    {
        $this->assertSame('[]', $this->echoed('POST', json: [])['raw']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function methodsWithAForm(): array
    {
        return ['POST' => ['POST'], 'PUT' => ['PUT'], 'PATCH' => ['PATCH'], 'DELETE' => ['DELETE']];
    }

    #[DataProvider('methodsWithAForm')]
    public function testFormArrivesAsStringsWithoutItsNulls(string $method): void
    {
        $echoed = $this->echoed($method, form: ['s' => 'a b&c', 't' => true, 'f' => false, 'i' => 1, 'n' => null, 'nest' => ['x' => [2]]]);

        $this->assertSame(['s' => 'a b&c', 't' => '1', 'f' => '0', 'i' => '1', 'nest' => ['x' => ['2']]], $echoed['body']);
        $this->assertSame('application/x-www-form-urlencoded', $echoed['type']);
    }

    public function testFormWrittenAsARawBodyArrivesTheSameWay(): void
    {
        $type = ['Content-Type' => ' Application/X-WWW-Form-Urlencoded ; charset=UTF-8'];

        $this->assertSame(['a' => ['1', '2']], $this->echoed('POST', body: 'a[]=1&a[]=2', headers: $type)['body']);
        $this->assertSame([], $this->echoed('GET', body: 'a=1', headers: $type)['body']);
    }

    public function testRawBodyWithoutAContentTypeIsNotParsed(): void
    {
        $echoed = $this->echoed('POST', body: '{"a":1}');

        $this->assertSame([[], '{"a":1}', null], [$echoed['body'], $echoed['raw'], $echoed['type']]);
    }

    public function testContentTypeInTheHeadersReplacesTheOneOfJsonWhateverItsCase(): void
    {
        $echoed = $this->echoed('POST', json: ['a' => 1], headers: ['content-type' => 'application/vnd.api+json']);

        $this->assertSame([['a' => 1], 'application/vnd.api+json'], [$echoed['body'], $echoed['type']]);
    }

    public function testUnreadableJsonIsAnsweredWith400(): void
    {
        $this->request('GET', '/echo', body: '{"a":', headers: ['Content-Type' => 'application/json'])->assertStatus(400);
    }

    public function testBodyIsHeldToTheLimitOfTheApplication(): void
    {
        $this->request('GET', '/echo', body: str_repeat('a', 1024))->assertStatus(200);
        $this->request('GET', '/echo', body: str_repeat('a', 1025))->assertStatus(413);
    }

    public function testRequestPassesThroughTheMiddleware(): void
    {
        $this->request('POST', '/echo', json: [])->assertStatus(403)->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function testExceptionOfTheControllerIsAnsweredAsTheApplicationAnswersIt(): void
    {
        Log::monolog()->setHandlers([new NullHandler()]);

        $this->request('GET', '/fail')->assertStatus(500);
    }

    public function testLogCanBeReadThroughAMonologHandler(): void
    {
        $handler = new TestHandler();
        Log::monolog()->setHandlers([$handler]);
        $this->request('GET', '/fail');

        $this->assertTrue($handler->hasCriticalThatContains('broken'));
    }

    public function testClientAddressAndHostAreThoseOfALocalRequest(): void
    {
        $echoed = $this->echoed('GET');

        $this->assertSame(['127.0.0.1', 'localhost', []], [$echoed['ip'], $echoed['host'], $echoed['form']]);
        $this->assertSame('a.test', $this->echoed('GET', headers: ['host' => 'a.test'])['host']);
        $this->request('GET', 'http://b.test:8080/echo')->assertJsonPath('host', 'b.test:8080');
    }

    public function testOriginIsComparedWithTheHost(): void
    {
        $this->request('POST', '/echo', json: [], headers: ['Origin' => 'http://localhost'])->assertStatus(200);
        $this->request('POST', '/echo', json: [], headers: ['Origin' => 'http://other.test'])->assertStatus(403);
    }

    public function testAnotherClientAddressIsSentWithAPsrRequest(): void
    {
        $request = new ServerRequest(
            'POST',
            '/echo',
            ['Content-Type' => 'application/json', 'Sec-Fetch-Site' => 'same-origin'],
            serverParams: ['REMOTE_ADDR' => '192.0.2.1'],
        );

        new TestResponse($this->app->run($request->withParsedBody(['a' => 1])))
            ->assertStatus(200)
            ->assertJsonPath('ip', '192.0.2.1')
            ->assertJsonPath('body', ['a' => 1]);
    }

    public function testContentTypeEndsWhereTheReaderOfTheMethodEndsIt(): void
    {
        foreach ([',x', ' x', ';x', ' ;x'] as $rest) {
            $headers = ['Content-Type' => 'application/x-www-form-urlencoded' . $rest];
            $this->assertSame(['a' => '1'], $this->echoed('POST', body: 'a=1', headers: $headers)['form'], $rest);
            $this->assertSame(
                str_contains($rest, ';') ? ['a' => '1'] : [],
                $this->echoed('PUT', body: 'a=1', headers: $headers)['form'],
                $rest,
            );
        }
        $this->assertThrows(
            InvalidArgumentException::class,
            fn () => $this->request('POST', '/echo', body: '--b--', headers: ['Content-Type' => 'multipart/form-data, boundary=b']),
        );
    }

    public function testMultipartBodyOfAnotherMethodStaysRaw(): void
    {
        $echoed = $this->request('GET', '/echo', body: '--b--', headers: ['Content-Type' => 'multipart/form-data; boundary=b'])->json();

        $this->assertSame(['--b--', []], [$echoed['raw'], $echoed['form']]);
    }

    public function testCookieHeaderAndMultipartBodyAreRefused(): void
    {
        $calls = [
            fn () => $this->request('GET', '/echo', headers: ['cookie' => 'theme=dark']),
            fn () => $this->request('POST', '/echo', body: '--b--', headers: ['Content-Type' => 'Multipart/Form-Data; boundary=b']),
        ];
        foreach ($calls as $call) {
            $this->assertSame(
                'Cookies and multipart bodies are not read here. Pass a PSR-7 request to $this->app->run().',
                $this->assertThrows(InvalidArgumentException::class, $call)->getMessage(),
            );
        }
    }

    public function testMoreThanOneBodyIsRefused(): void
    {
        $calls = [
            fn () => $this->request('POST', '/echo', json: [], form: []),
            fn () => $this->request('POST', '/echo', json: [], body: ''),
            fn () => $this->request('POST', '/echo', form: [], body: ''),
        ];
        foreach ($calls as $call) {
            $this->assertSame('Give only one of json, form and body.', $this->assertThrows(InvalidArgumentException::class, $call)->getMessage());
        }
    }

    public function testFormThatWouldNotArriveIsRefused(): void
    {
        $calls = [
            fn () => $this->request('GET', '/echo', form: ['a' => 1]),
            fn () => $this->request('POST', '/echo', form: ['a' => 1], headers: ['Content-Type' => 'application/json']),
        ];
        foreach ($calls as $call) {
            $this->assertSame(
                'A form is sent only with POST, PUT, PATCH, DELETE and the Content-Type application/x-www-form-urlencoded.',
                $this->assertThrows(InvalidArgumentException::class, $call)->getMessage(),
            );
        }
    }

    public function testJsonThatCannotBeEncodedIsRefused(): void
    {
        $this->assertThrows(JsonException::class, fn () => $this->request('POST', '/echo', json: ["\xFF"]));
    }

    public function testResolveGivesTheEntryOfTheContainer(): void
    {
        $this->assertSame($this->app, $this->resolve(Application::class));
    }

    public function testResolveRefusesAnEntryOfAnotherType(): void
    {
        $this->app->container->instance(stdClass::class, 'text');
        $e = $this->assertThrows(LogicException::class, fn () => $this->resolve(stdClass::class));

        $this->assertSame('The container entry "stdClass" is not an instance of it, got string.', $e->getMessage());
        $this->assertThrows(EntryNotFoundException::class, fn () => $this->resolve(Countable::class));
    }

    public function testTimeIsTheSystemsUntilFrozen(): void
    {
        $before = new SystemClock()->now();
        $now    = $this->resolve(ClockInterface::class)->now();

        $this->assertGreaterThanOrEqual($before, $now);
        $this->assertLessThan(60, $now->getTimestamp() - $before->getTimestamp());
    }

    public function testFrozenTimeReachesRequestsAndObjectsMadeEarlier(): void
    {
        $clock = $this->resolve(ClockInterface::class);
        $this->request('GET', '/year')->assertStatus(200);
        $this->freezeTime(new DateTimeImmutable('2001-01-01'));

        $this->assertSame('2001', (string) $this->request('GET', '/year')->psrResponse()->getBody());
        $this->assertSame('2001', $clock->now()->format('Y'));
    }

    public function testFreezingAfterTheClockWasReplacedIsRefused(): void
    {
        $this->app->container->instance(ClockInterface::class, new FrozenClock(new DateTimeImmutable('1999-01-01')));
        $e = $this->assertThrows(LogicException::class, fn () => $this->freezeTime(new DateTimeImmutable('2001-01-01')));

        $this->assertSame('freezeTime() cannot change the clock: the test registered another one in the container.', $e->getMessage());
    }

    public function testBootingAgainForgetsTheLastApplication(): void
    {
        $first = $this->app;
        $this->freezeTime(new DateTimeImmutable('2001-01-01'));
        $this->bootSloopApplication();

        $this->assertNotSame($first, $this->app);
        $this->assertNotSame('2001', $this->resolve(ClockInterface::class)->now()->format('Y'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function otherEnvironments(): array
    {
        return ['another one' => ['local', '"local"'], 'not set' => ['', 'not set']];
    }

    #[DataProvider('otherEnvironments')]
    public function testAnotherEnvironmentIsRefused(string $environment, string $shown): void
    {
        $this->environment = $environment;
        $e                 = $this->assertThrows(LogicException::class, $this->bootSloopApplication(...));

        $this->assertSame(
            'Tests must run with APP_ENV set to "testing", but it is ' . $shown
            . '. Write <env name="APP_ENV" value="testing" force="true"/> in the <php> element of phpunit.xml.',
            $e->getMessage(),
        );
        // What tearDown() would find.
        $this->assertFalse(new ReflectionProperty(TestCase::class, 'app')->isInitialized($this));
        $this->assertFalse(Config::isLoaded());
        $this->environment = 'testing';
        $this->bootSloopApplication();
    }

    public function testStateIsForgottenAfterTheClassToo(): void
    {
        // Without the attribute PHPUnit would not call the method.
        $attributes = new ReflectionMethod(TestCase::class, 'forgetSloopApplication')->getAttributes(AfterClass::class);
        $this->assertSame([\PHP_INT_MIN], array_map(static fn ($attribute): int => $attribute->newInstance()->priority(), $attributes));

        self::forgetSloopApplication();

        $this->assertFalse(Config::isLoaded());
        $this->bootSloopApplication();
    }

    public function testDroppingLeavesNothingOfTheApplication(): void
    {
        $application = WeakReference::create($this->app);
        $this->dropSloopApplication();

        $this->assertNull($application->get());
        $this->assertFalse(new ReflectionProperty(TestCase::class, 'app')->isInitialized($this));
        $this->assertFalse(new ReflectionProperty(TestCase::class, 'testClock')->isInitialized($this));
        $this->assertFalse(Config::isLoaded());
        $this->assertFalse(Env::isImmutable());
        $this->assertThrows(LogicException::class, static fn () => Path::base());
        $this->assertThrows(LogicException::class, static fn () => Log::monolog());

        $this->bootSloopApplication();
    }
}
