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
     * value are. A PHP list stands for a JSON array and any other array for an
     * object, so an object with the keys 0, 1, ... is not equal to a list. An
     * empty array stands for both. In a body where a key starts with a NUL
     * character, the two are not told apart.
     *
     * @param  array<array-key, mixed>    $expected Whole body
     * @return self
     * @throws ExpectationFailedException If the body differs, or is not a JSON object or array
     */
    public function assertJson(array $expected): self
    {
        Assert::assertSame(self::sorted($expected), self::sorted($this->json()), $this->withBody('The JSON is not the expected one.'));
        $this->assertSameKinds($expected, $this->decoded(false), '');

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

        // The same steps as Arr::get(), through objects.
        $place = $this->decoded(false);
        foreach (\array_key_exists($path, $json) ? [$path] : explode('.', $path) as $segment) {
            $place = ((array) $place)[$segment] ?? null;
        }
        $this->assertSameKinds($expected, $place, $path . '.');

        return $this;
    }

    /**
     * Check that the JSON body has the given keys, whatever their values.
     *
     * A string names a key that must exist. A key holding an array names an
     * object or a list and the structure inside it. The key '*' applies its
     * structure to every element of a list, so it checks nothing in an empty
     * one. An object there fails, unless it is empty; in a body where a key
     * starts with a NUL character, one with the keys 0, 1, ... passes too.
     * Keys the structure does not name are allowed.
     *
     * Example: `['data' => ['*' => ['id', 'name']], 'meta']`.
     *
     * @param  array<array-key, mixed>    $structure Keys the body must have
     * @return self
     * @throws ExpectationFailedException If a key is missing, a place that must hold keys does not hold an object or a list, or a place given '*' holds an object with keys
     * @throws InvalidArgumentException   If the structure holds something other than key names and nested structures
     */
    public function assertJsonStructure(array $structure): self
    {
        $this->checkStructure($structure, $this->json(), $this->decoded(false), '');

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
        $decoded = $this->decoded(true);
        Assert::assertIsArray($decoded, $this->withBody('The body is not a JSON object or array.'));

        return $decoded;
    }

    /**
     * Decode the body.
     *
     * @param  bool  $associative True to read objects as arrays, false to keep them apart from lists
     * @return mixed
     */
    private function decoded(bool $associative): mixed
    {
        return json_decode((string) $this->response->getBody(), $associative, flags: \JSON_BIGINT_AS_STRING);
    }

    /**
     * Check that the JSON has an array where a PHP list is expected and an object where another array is.
     *
     * Reading an object as an array loses the difference when its keys are
     * 0, 1, ..., which is what a list filtered or sorted with its keys kept
     * turns into. PHP cannot read a body as objects when a key in it starts
     * with a NUL character; the kinds in such a body are not checked.
     *
     * @param  mixed                      $expected Expected value, already found equal as an array
     * @param  mixed                      $actual   Decoded JSON with its objects kept
     * @param  string                     $prefix   Path of this level, with a trailing dot unless it is the top
     * @return void
     * @throws ExpectationFailedException If one is an array and the other an object
     */
    private function assertSameKinds(mixed $expected, mixed $actual, string $prefix): void
    {
        if (!\is_array($expected) || $expected === [] || $actual === null) {
            return;
        }

        $list = array_is_list($expected);
        Assert::assertSame(
            $list,
            \is_array($actual),
            $this->withBody('The JSON has ' . ($list ? 'an object where a list' : 'a list where an object') . ' is expected at "' . rtrim($prefix, '.') . '".'),
        );
        $values = (array) $actual;
        foreach ($expected as $key => $value) {
            $this->assertSameKinds($value, $values[$key], $prefix . $key . '.');
        }
    }

    /**
     * Check one level of a structure and the levels inside it.
     *
     * @param  array<array-key, mixed>    $structure Keys this level must have
     * @param  array<array-key, mixed>    $json      This level of the body
     * @param  mixed                      $place     The same level with its objects kept, or null when PHP cannot read the body so
     * @param  string                     $prefix    Path of this level, with a trailing dot unless it is the top
     * @return void
     * @throws ExpectationFailedException If a key is missing, a place that must hold keys does not hold an object or a list, or a place given '*' holds an object with keys
     * @throws InvalidArgumentException   If the structure holds something other than key names and nested structures
     */
    private function checkStructure(array $structure, array $json, mixed $place, string $prefix): void
    {
        foreach ($structure as $key => $inside) {
            if (\is_int($key) && \is_string($inside)) {
                Assert::assertArrayHasKey($inside, $json, $this->withBody('The JSON has no "' . $prefix . $inside . '".'));

                continue;
            }

            if (!\is_array($inside)) {
                throw new InvalidArgumentException('The structure at "' . $prefix . $key . '" must be a key name in a list or an array of keys.');
            }

            if ($key === '*') {
                $this->assertList($json, $place, $prefix);
            } else {
                Assert::assertArrayHasKey($key, $json, $this->withBody('The JSON has no "' . $prefix . $key . '".'));
            }

            foreach ($key === '*' ? $json : [$key => $json[$key]] as $name => $value) {
                Assert::assertIsArray($value, $this->withBody('The JSON has no object or list at "' . $prefix . $name . '".'));
                $this->checkStructure($inside, $value, ((array) $place)[$name] ?? null, $prefix . $name . '.');
            }
        }
    }

    /**
     * Check that a level of the body given '*' is a list, or empty.
     *
     * @param  array<array-key, mixed>    $json   This level of the body
     * @param  mixed                      $place  The same level with its objects kept, or null when PHP cannot read the body so
     * @param  string                     $prefix Path of this level, with a trailing dot unless it is the top
     * @return void
     * @throws ExpectationFailedException If it is an object with keys
     */
    private function assertList(array $json, mixed $place, string $prefix): void
    {
        Assert::assertTrue(
            $json === [] || ($place === null ? array_is_list($json) : \is_array($place)),
            $this->withBody('The JSON has an object where a list is expected at "' . rtrim($prefix, '.') . '".'),
        );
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
