<?php

declare(strict_types=1);

namespace Sloop\Testing;

use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\ExpectationFailedException;
use Psr\Http\Message\ResponseInterface;
use Sloop\Support\Arr;

/**
 * A response with the checks a test makes on it.
 *
 * Each check returns the same object, so checks can be chained. A failed one
 * shows the response body, which is where the reason usually is.
 */
final readonly class TestResponse
{
    /**
     * Wrap a response, such as one Application::run() returned.
     *
     * @param ResponseInterface $response Response to check
     */
    public function __construct(private ResponseInterface $response)
    {
    }

    /**
     * The PSR-7 response.
     *
     * @return ResponseInterface
     */
    public function psrResponse(): ResponseInterface
    {
        return $this->response;
    }

    /**
     * Check the status code.
     *
     * @param  int                        $expected Status code the response must have
     * @return self
     * @throws ExpectationFailedException If the response has another status code
     */
    public function assertStatus(int $expected): self
    {
        Assert::assertSame($expected, $this->response->getStatusCode(), $this->withBody('The status code is not the expected one.'));

        return $this;
    }

    /**
     * Check that a header is present with exactly the given value.
     *
     * A header sent more than once is compared as PSR-7's getHeaderLine()
     * writes it: the values joined with a comma, and with the spaces that
     * implementation puts after it.
     *
     * @param  string                     $name     Header name, in any letter case
     * @param  string                     $expected Whole value the header must have
     * @return self
     * @throws ExpectationFailedException If the header is missing or has another value
     */
    public function assertHeader(string $name, string $expected): self
    {
        Assert::assertTrue($this->response->hasHeader($name), $this->withBody('The response has no "' . $name . '" header.'));
        Assert::assertSame($expected, $this->response->getHeaderLine($name), $this->withBody('The "' . $name . '" header has another value.'));

        return $this;
    }

    /**
     * Check that the JSON body as a whole equals the given value.
     *
     * A key the array does not name fails the check. The order of the keys of
     * an object is not compared; the order of a list and the type of every
     * value are. An empty object and an empty list are the same here.
     *
     * @param  array<array-key, mixed>    $expected Whole body
     * @return self
     * @throws ExpectationFailedException If the body differs, or is not a JSON object or array
     */
    public function assertJson(array $expected): self
    {
        Assert::assertSame(self::sorted($expected), self::sorted($this->json()), $this->withBody('The JSON is not the expected one.'));

        return $this;
    }

    /**
     * Check the value at one place of the JSON body.
     *
     * The place must exist, so expecting null does not pass for a missing
     * key. The value is compared as assertJson() compares the whole body.
     *
     * @param  string                     $path     Dot-notated path, read as Arr::get() reads it
     * @param  mixed                      $expected Value the place must hold
     * @return self
     * @throws ExpectationFailedException If the place is missing or holds another value, or the body is not a JSON object or array
     */
    public function assertJsonPath(string $path, mixed $expected): self
    {
        $json = $this->json();
        Assert::assertTrue(Arr::has($json, $path), $this->withBody('The JSON has no "' . $path . '".'));
        Assert::assertSame(self::sorted($expected), self::sorted(Arr::get($json, $path)), $this->withBody('The JSON has another value at "' . $path . '".'));

        return $this;
    }

    /**
     * Check that the JSON body has the given keys, whatever their values.
     *
     * A string names a key that must exist. A key holding an array names an
     * object or a list and the structure inside it. The key '*' applies its
     * structure to every element, so it checks nothing in an empty list. Keys
     * the structure does not name are allowed.
     *
     * Example: `['data' => ['*' => ['id', 'name']], 'meta']`.
     *
     * @param  array<array-key, mixed>    $structure Keys the body must have
     * @return self
     * @throws ExpectationFailedException If a key is missing, or a place that must hold keys does not hold an object or a list
     * @throws InvalidArgumentException   If the structure holds something other than key names and nested structures
     */
    public function assertJsonStructure(array $structure): self
    {
        $this->checkStructure($structure, $this->json(), '');

        return $this;
    }

    /**
     * The JSON body as an array.
     *
     * An integer beyond the int range is read as a string, so that no digit
     * is lost.
     *
     * @return array<array-key, mixed>
     * @throws ExpectationFailedException If the body is not a JSON object or array
     */
    public function json(): array
    {
        $decoded = json_decode((string) $this->response->getBody(), true, flags: \JSON_BIGINT_AS_STRING);
        Assert::assertIsArray($decoded, $this->withBody('The body is not a JSON object or array.'));

        return $decoded;
    }

    /**
     * Check one level of a structure and the levels inside it.
     *
     * @param  array<array-key, mixed>    $structure Keys this level must have
     * @param  array<array-key, mixed>    $json      This level of the body
     * @param  string                     $prefix    Path of this level, with a trailing dot unless it is the top
     * @return void
     * @throws ExpectationFailedException If a key is missing, or a place that must hold keys does not hold an object or a list
     * @throws InvalidArgumentException   If the structure holds something other than key names and nested structures
     */
    private function checkStructure(array $structure, array $json, string $prefix): void
    {
        foreach ($structure as $key => $inside) {
            if (\is_int($key) && \is_string($inside)) {
                Assert::assertArrayHasKey($inside, $json, $this->withBody('The JSON has no "' . $prefix . $inside . '".'));

                continue;
            }

            if (!\is_array($inside)) {
                throw new InvalidArgumentException('The structure at "' . $prefix . $key . '" must be a key name in a list or an array of keys.');
            }

            if ($key !== '*') {
                Assert::assertArrayHasKey($key, $json, $this->withBody('The JSON has no "' . $prefix . $key . '".'));
            }

            foreach ($key === '*' ? $json : [$key => $json[$key]] as $name => $value) {
                Assert::assertIsArray($value, $this->withBody('The JSON has no object or list at "' . $prefix . $name . '".'));
                $this->checkStructure($inside, $value, $prefix . $name . '.');
            }
        }
    }

    /**
     * Put the keys of every object in one order, so that only their values are compared.
     *
     * @param  mixed $value Decoded JSON, or the value it is compared with
     * @return mixed
     */
    private static function sorted(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value, \SORT_STRING);
        }

        return array_map(self::sorted(...), $value);
    }

    /**
     * Add the response body to the message of a failed check.
     *
     * @param  string $message What was wrong
     * @return string
     */
    private function withBody(string $message): string
    {
        return $message . "\nResponse body:\n" . $this->response->getBody();
    }
}
