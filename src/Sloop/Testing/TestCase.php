<?php

declare(strict_types=1);

namespace Sloop\Testing;

use DateTimeInterface;
use InvalidArgumentException;
use JsonException;
use LogicException;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sloop\Config\Config;
use Sloop\Container\ContainerException;
use Sloop\Container\EntryNotFoundException;
use Sloop\Foundation\Application;
use Sloop\Foundation\Path;
use Sloop\Http\Request\JsonBody;
use Sloop\Http\Request\RawBody;
use Sloop\Log\Log;
use Sloop\Support\Env;
use Sloop\Validation\ValidationMessages;

/**
 * Base class for tests that send requests to the application.
 *
 * Every test gets an application of its own, made by createApplication()
 * before setUp() runs and dropped after tearDown(). A subclass may write
 * setUp() without calling the parent's.
 *
 * It extends PHPUnit's TestCase, so an application that uses it has PHPUnit
 * in its own require-dev; this package does not require it.
 */
abstract class TestCase extends PHPUnitTestCase
{
    /**
     * Name of the environment the tests run in, compared with APP_ENV.
     *
     * @var string
     */
    private const string ENVIRONMENT = 'testing';

    /**
     * Methods whose form body PHP or the framework reads into the parsed body.
     *
     * @var list<string>
     */
    private const array FORM_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * Media type of the forms request() sends.
     *
     * @var string
     */
    private const string FORM_TYPE = 'application/x-www-form-urlencoded';

    /**
     * Application of the running test.
     *
     * @var Application
     */
    protected private(set) Application $app;

    /**
     * Clock the container of the running test hands out.
     *
     * @var AdjustableClock
     */
    private AdjustableClock $testClock;

    /**
     * Make the application the test uses, with the entries it registers.
     *
     * Requiring the file public/index.php makes its application from keeps
     * the two the same.
     *
     * @return Application
     */
    abstract protected function createApplication(): Application;

    /**
     * Make the application before the test and put the adjustable clock in it.
     *
     * The priority puts it before every other #[Before] method and setUp().
     *
     * @internal Called by PHPUnit.
     *
     * @return void
     * @throws LogicException     If APP_ENV of the application is not "testing", or the entry registered as the clock is not one
     * @throws ContainerException If the clock createApplication() registered cannot be resolved
     */
    #[Before(\PHP_INT_MAX)]
    final protected function bootSloopApplication(): void
    {
        self::forgetApplicationState();
        $this->app = $this->createApplication();

        // Read after the application is made: createApplication() may load a
        // .env file, and this is the value the config was chosen by.
        $environment = Env::get('APP_ENV');
        if ($environment !== self::ENVIRONMENT) {
            throw new LogicException(
                'Tests must run with APP_ENV set to "' . self::ENVIRONMENT . '", but it is '
                . ($environment === null ? 'not set' : '"' . $environment . '"')
                . '. Write <env name="APP_ENV" value="' . self::ENVIRONMENT . '" force="true"/> in the <php> element of phpunit.xml.',
            );
        }

        $this->testClock = new AdjustableClock($this->resolve(ClockInterface::class));
        $this->app->container->instance(ClockInterface::class, $this->testClock);
    }

    /**
     * Drop the application after the test.
     *
     * The priority puts it after tearDown() and every other #[After] method.
     * PHPUnit keeps every test object until the end of the run, so an
     * application left in it would keep its database connections open. The
     * application and its container refer to each other, so the connections
     * close only when the cycle is collected.
     *
     * @internal Called by PHPUnit.
     *
     * @return void
     */
    #[After(\PHP_INT_MIN)]
    final protected function dropSloopApplication(): void
    {
        unset($this->app, $this->testClock);
        self::forgetApplicationState();
        gc_collect_cycles();
    }

    /**
     * Send a request to the application and return its response.
     *
     * The request passes through the middleware, routing and error handling
     * as one from a client does. The body is given in one of three ways:
     * $json is encoded and keeps the types of its values, $form is sent as an
     * HTML form is, where every value is a string and a null one is left out,
     * and $body is sent as it is. The first two add the Content-Type.
     *
     * A form body reaches the application only with POST, PUT, PATCH and
     * DELETE, as outside a test. Files and cookies are not sent; for those,
     * pass a PSR-7 request to $this->app->run() and wrap the response in a
     * TestResponse.
     *
     * @param  string                       $method  HTTP method, in upper case
     * @param  string                       $uri     Path, with a query string if any
     * @param  array<array-key, mixed>|null $json    Body to send as JSON
     * @param  array<array-key, mixed>|null $form    Body to send as a form
     * @param  string|null                  $body    Body to send as it is
     * @param  array<string, string>        $headers Header values by name; a Content-Type here replaces the one $json adds
     * @return TestResponse
     * @throws InvalidArgumentException     If more than one body is given, $form is given with a method that does not send a form or with another Content-Type, or the URI or a header cannot be written
     * @throws JsonException                If $json cannot be encoded
     * @throws LogicException               When the entry registered as the response formatter is not one while the application builds an error response
     * @throws ContainerException           When the response formatter cannot be resolved while the application builds an error response
     */
    protected function request(
        string $method,
        string $uri,
        ?array $json = null,
        ?array $form = null,
        ?string $body = null,
        array $headers = [],
    ): TestResponse {
        if (\count(array_filter([$json, $form, $body], static fn (array|string|null $given): bool => $given !== null)) > 1) {
            throw new InvalidArgumentException('Give only one of json, form and body.');
        }

        $request = new ServerRequest($method, $uri, $headers);

        if ($json !== null) {
            $body    = json_encode($json, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION);
            $request = $request->hasHeader('Content-Type') ? $request : $request->withHeader('Content-Type', 'application/json');
        }

        if ($form !== null) {
            $body    = http_build_query($form, '', '&');
            $request = $request->hasHeader('Content-Type') ? $request : $request->withHeader('Content-Type', self::FORM_TYPE);
            if (!self::carriesForm($request)) {
                throw new InvalidArgumentException('A form is sent only with ' . implode(', ', self::FORM_METHODS) . ' and the Content-Type ' . self::FORM_TYPE . '.');
            }
        }

        return new TestResponse($this->app->run($this->withRequestBody($request, $body ?? '')));
    }

    /**
     * Resolve an entry of the application's container.
     *
     * @template T of object
     * @param  class-string<T>        $class Class or interface the entry is registered as
     * @return T
     * @throws LogicException         If the entry is not an instance of the class
     * @throws EntryNotFoundException If the class is neither registered in the container nor an instantiable class
     * @throws ContainerException     If the container knows the class but cannot resolve it
     */
    protected function resolve(string $class): object
    {
        $entry = $this->app->container->get($class);
        if (!$entry instanceof $class) {
            throw new LogicException('The container entry "' . $class . '" is not an instance of it, got ' . get_debug_type($entry) . '.');
        }

        return $entry;
    }

    /**
     * Make the clock of the application return the given time until the end of the test.
     *
     * It reaches the code that takes Psr\Clock\ClockInterface from the
     * container, whether the object was made before or after this call. It
     * does not reach new DateTimeImmutable(), nor an object
     * createApplication() made with the clock before returning.
     *
     * @param  DateTimeInterface  $now Time to return, in the time zone it carries
     * @return void
     * @throws LogicException     If the test registered another clock in the container, which this could not change
     * @throws ContainerException If the clock the test registered cannot be resolved
     */
    protected function freezeTime(DateTimeInterface $now): void
    {
        if ($this->app->container->get(ClockInterface::class) !== $this->testClock) {
            throw new LogicException('freezeTime() cannot change the clock: the test registered another one in the container.');
        }

        $this->testClock->freeze($now);
    }

    /**
     * Whether the request is one whose body is read as a form.
     *
     * @param  ServerRequestInterface $request Request with its headers
     * @return bool
     */
    private static function carriesForm(ServerRequestInterface $request): bool
    {
        $mediaType = strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0]));

        return $mediaType === self::FORM_TYPE && \in_array($request->getMethod(), self::FORM_METHODS, true);
    }

    /**
     * Attach the body as the application does when it builds a request from the globals.
     *
     * Application::run() does not read the body of a request it is given, so
     * the form values, the JSON and the size limit are handled here.
     *
     * @param  ServerRequestInterface $request Request with its headers
     * @param  string                 $body    Raw body
     * @return ServerRequestInterface
     */
    private function withRequestBody(ServerRequestInterface $request, string $body): ServerRequestInterface
    {
        if (self::carriesForm($request)) {
            // What PHP does to fill $_POST.
            parse_str($body, $fields);
            $request = $request->withParsedBody($fields);
        }

        return JsonBody::parse(RawBody::read($request, static fn (): string => $body, $this->app->maxBodySize));
    }

    /**
     * Forget what the last application left in the static classes.
     *
     * A second application in the same process is refused while the config
     * of the first is loaded.
     *
     * @return void
     */
    private static function forgetApplicationState(): void
    {
        Path::reset();
        Config::reset();
        Env::reset();
        Log::reset();
        ValidationMessages::reset();
    }
}
