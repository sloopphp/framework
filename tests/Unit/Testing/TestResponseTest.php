<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Testing;

use Closure;
use InvalidArgumentException;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use Sloop\Testing\TestResponse;
use Sloop\Tests\Support\ThrowsAssertions;

final class TestResponseTest extends TestCase
{
    use ThrowsAssertions;

    private function response(string $body): TestResponse
    {
        return new TestResponse(new Response(200, ['X-Kind' => ['a', 'b'], 'X-Empty' => ''], $body));
    }

    private function readOnce(string $body): TestResponse
    {
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('isSeekable')->willReturn(false);
        $stream->method('__toString')->willReturn($body, '');

        return new TestResponse(new Response(200, [], $stream));
    }

    // assertThrows() rethrows assertion failures, which are what is expected here.
    private function failureOf(Closure $check): string
    {
        try {
            $check();
        } catch (ExpectationFailedException $failure) {
            return $failure->getMessage();
        }

        self::fail('The check passed.');
    }

    private function assertShows(string $reason, string $body, string $message): void
    {
        $this->assertStringStartsWith($reason . "\n", $message);
        $this->assertStringEndsWith("\nResponse body:\n" . $body, $message);
        $this->assertSame(1, substr_count($message, 'Response body:'));
    }

    public function testGivesBackTheWrappedResponse(): void
    {
        $psr = new Response();

        $this->assertSame($psr, new TestResponse($psr)->psrResponse());
    }

    public function testTheBodyOfTheWrappedResponseIsLeftAtItsStart(): void
    {
        $response = $this->response('{"a":1}')->assertStatus(200);

        $this->assertSame('{"a":1}', $response->psrResponse()->getBody()->getContents());
    }

    public function testBodyThatCanBeReadOnlyOnceIsCheckedLikeAnyOther(): void
    {
        $response = $this->readOnce('{"a":{"0":1}}')->assertStatus(200)->assertJsonStructure(['a']);

        $this->assertStringEndsWith(
            "\nResponse body:\n" . '{"a":{"0":1}}',
            $this->failureOf(static fn () => $response->assertJson(['a' => [1]])),
        );
        $this->assertSame('{"a":{"0":1}}', $response->psrResponse()->getBody()->getContents());
        $this->assertSame('{"a":{"0":1}}', (string) $response->psrResponse()->getBody());
    }

    public function testEveryCheckReturnsTheSameObject(): void
    {
        $response = $this->response('{"a":1}');

        $this->assertSame($response, $response->assertStatus(200));
        $this->assertSame($response, $response->assertHeader('X-Empty', ''));
        $this->assertSame($response, $response->assertJson(['a' => 1]));
        $this->assertSame($response, $response->assertJsonPath('a', 1));
        $this->assertSame($response, $response->assertJsonStructure(['a']));
    }

    public function testAnotherStatusFailsAndShowsTheBody(): void
    {
        $message = $this->failureOf(fn () => $this->response('{"error":"taken"}')->assertStatus(201));

        $this->assertShows('The status code is not the expected one.', '{"error":"taken"}', $message);
    }

    public function testHeaderNameIgnoresCaseAndTheWholeValueIsCompared(): void
    {
        $this->response('')->assertHeader('x-kind', 'a, b');

        $this->assertStringContainsString(
            'The "X-Kind" header has another value.',
            $this->failureOf(fn () => $this->response('')->assertHeader('X-Kind', 'a')),
        );
    }

    public function testMissingHeaderFailsEvenWhenAnEmptyValueIsExpected(): void
    {
        $this->assertStringContainsString(
            'The response has no "X-None" header.',
            $this->failureOf(fn () => $this->response('')->assertHeader('X-None', '')),
        );
    }

    /**
     * @return array<string, array{string, array<array-key, mixed>}>
     */
    public static function equalJson(): array
    {
        return [
            'same'                              => ['{"a":1,"b":null}', ['a' => 1, 'b' => null]],
            'keys in another order'             => ['{"b":1,"a":2}', ['a' => 2, 'b' => 1]],
            'nested keys in another order'      => ['{"d":[{"b":1,"a":2}]}', ['d' => [['a' => 2, 'b' => 1]]]],
            'number keys mixed with name keys'  => ['{"10":1,"9a":2,"x":3}', ['x' => 3, '9a' => 2, 10 => 1]],
            'number keys turned'                => [
                '{"0":0,"1":1,"2":2,"3":3,"4":4,"5":5,"6":6,"7":7,"8":8,"9":9,"10":10}',
                array_reverse(range(0, 10), true),
            ],
            'empty object and empty list'       => ['{}', []],
            'integer beyond the int range'      => ['{"a":12345678901234567890}', ['a' => '12345678901234567890']],
        ];
    }

    /**
     * @param array<array-key, mixed> $expected
     */
    #[DataProvider('equalJson')]
    public function testJsonEqualAsAWholePasses(string $body, array $expected): void
    {
        $this->response($body)->assertJson($expected);
    }

    /**
     * @return array<string, array{string, array<array-key, mixed>}>
     */
    public static function differentJson(): array
    {
        return [
            'extra key'             => ['{"a":1,"secret":2}', ['a' => 1]],
            'missing key'           => ['{"a":1}', ['a' => 1, 'b' => null]],
            'another type'          => ['{"a":1}', ['a' => '1']],
            'integer for float'     => ['{"a":1}', ['a' => 1.0]],
            'list in another order' => ['[1,2]', [2, 1]],
            'longer list'           => ['[{"id":1},{"id":2}]', [['id' => 1]]],
        ];
    }

    /**
     * @param array<array-key, mixed> $expected
     */
    #[DataProvider('differentJson')]
    public function testJsonThatDiffersFailsAndShowsTheBody(string $body, array $expected): void
    {
        $message = $this->failureOf(fn () => $this->response($body)->assertJson($expected));

        $this->assertShows('The JSON is not the expected one.', $body, $message);
    }

    public function testDifferenceOfALongListIsShownInItsOrder(): void
    {
        $failure = null;
        try {
            $this->response('[0,1,2,3,4,5,6,7,8,9,10]')->assertJson([0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 11]);
        } catch (ExpectationFailedException $e) {
            $failure = $e->getComparisonFailure();
        }

        $this->assertNotNull($failure);
        $this->assertMatchesRegularExpression('/ 9 => 9,\s+10 => 11,/', $failure->getExpectedAsString());
        $this->assertMatchesRegularExpression('/ 9 => 9,\s+10 => 10,/', $failure->getActualAsString());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function bodiesWithoutAnArray(): array
    {
        return ['empty' => [''], 'text' => ['oops'], 'number' => ['1'], 'null' => ['null']];
    }

    #[DataProvider('bodiesWithoutAnArray')]
    public function testBodyThatIsNotAJsonObjectOrArrayFails(string $body): void
    {
        $checks = [
            static fn (TestResponse $response): array => $response->json(),
            static fn (TestResponse $response): TestResponse => $response->assertJson([]),
            static fn (TestResponse $response): TestResponse => $response->assertJsonPath('a', null),
            static fn (TestResponse $response): TestResponse => $response->assertJsonStructure([]),
        ];
        foreach ($checks as $check) {
            $message = $this->failureOf(fn () => $check($this->response($body)));

            $this->assertShows('The body is not a JSON object or array.', $body, $message);
        }
    }

    /**
     * @return array<string, array{string, array<array-key, mixed>, string}>
     */
    public static function otherKinds(): array
    {
        return [
            'object for a list'               => ['{"0":"a","1":"b"}', ['a', 'b'], 'an object where a list is expected at "".'],
            'object with its keys turned'     => ['{"1":"b","0":"a"}', ['a', 'b'], 'an object where a list is expected at "".'],
            'object for a nested list'        => ['{"d":[{"r":{"0":1}}]}', ['d' => [['r' => [1]]]], 'an object where a list is expected at "d.0.r".'],
            'list for an object'              => ['{"d":["a","b"]}', ['d' => [1 => 'b', 0 => 'a']], 'a list where an object is expected at "d".'],
        ];
    }

    /**
     * @param array<array-key, mixed> $expected
     */
    #[DataProvider('otherKinds')]
    public function testListAndObjectAreNotEqual(string $body, array $expected, string $shown): void
    {
        $message = $this->failureOf(fn () => $this->response($body)->assertJson($expected));

        $this->assertShows('The JSON has ' . $shown, $body, $message);
    }

    public function testListAndObjectAtAPathAreNotEqual(): void
    {
        $response = $this->response('{"a.b":{"0":1},"a":{"b":[1],"c":{"0":{"0":1}}}}');

        $this->assertStringContainsString(
            'The JSON has an object where a list is expected at "a.b".',
            $this->failureOf(static fn () => $response->assertJsonPath('a.b', [1])),
        );
        $this->assertStringContainsString(
            'The JSON has an object where a list is expected at "a.c.0".',
            $this->failureOf(static fn () => $response->assertJsonPath('a.c.0', [1])),
        );
        $this->assertStringContainsString(
            'The JSON has an object where a list is expected at "d.0".',
            $this->failureOf(fn () => $this->response('{"d":[{"0":1}]}')->assertJsonPath('d', [[1]])),
        );
    }

    public function testBodyWithAKeyPhpCannotReadAsAPropertyIsStillCompared(): void
    {
        $response = $this->response('{"d":["a"],"\\' . 'u0000k":1}');

        $response->assertJson(['d' => ['a'], "\0k" => 1])->assertJsonPath('d', ['a']);
        $this->assertStringContainsString(
            'The JSON is not the expected one.',
            $this->failureOf(static fn () => $response->assertJson(['d' => ['a'], "\0k" => 2])),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function objectsForAList(): array
    {
        return [
            'keys with a gap'               => ['{"data":[{"r":{"1":{"id":1}}}]}', 'data.0.r'],
            'keys from 0'                   => ['{"data":[{"r":[]},{"r":{"0":{"id":1}}}]}', 'data.1.r'],
            'in a body unreadable as object' => ['{"data":[{"r":{"1":{"id":1}}}],"\\' . 'u0000k":1}', 'data.0.r'],
        ];
    }

    #[DataProvider('objectsForAList')]
    public function testStructureOfEveryElementNeedsAList(string $body, string $path): void
    {
        $message = $this->failureOf(
            fn () => $this->response($body)->assertJsonStructure(['data' => ['*' => ['r' => ['*' => ['id']]]]]),
        );

        $this->assertStringContainsString('The JSON has an object where a list is expected at "' . $path . '".', $message);
    }

    public function testStructureOfEveryElementAllowsAnEmptyObjectAndAnyReadableList(): void
    {
        $this->response('{"data":{}}')->assertJsonStructure(['data' => ['*' => ['id']]]);
        $this->response('{"data":[{"id":1}],"\\' . 'u0000k":1}')->assertJsonStructure(['data' => ['*' => ['id']]]);
    }

    public function testJsonReadsTheBodyAsAnArray(): void
    {
        $this->assertSame(['data' => ['id' => 10, 'rate' => 1.0]], $this->response('{"data":{"id":10,"rate":1.0}}')->json());
    }

    public function testJsonPathFindsNestedValuesAndNull(): void
    {
        $this->response('{"a":[{"b":2}],"n":null,"o":{"y":1,"x":2}}')
            ->assertJsonPath('a.0.b', 2)
            ->assertJsonPath('n', null)
            ->assertJsonPath('o', ['x' => 2, 'y' => 1]);
    }

    public function testJsonPathTakesAKeyWithADotFirst(): void
    {
        $this->response('{"a.b":1,"a":{"b":2}}')->assertJsonPath('a.b', 1);
    }

    public function testJsonPathOfAMissingKeyFailsEvenWhenNullIsExpected(): void
    {
        $message = $this->failureOf(fn () => $this->response('{"a":{}}')->assertJsonPath('a.b', null));

        $this->assertShows('The JSON has no "a.b".', '{"a":{}}', $message);
    }

    public function testJsonPathWithAnotherValueOrTypeFails(): void
    {
        $message = $this->failureOf(fn () => $this->response('{"a":1}')->assertJsonPath('a', '1'));

        $this->assertShows('The JSON has another value at "a".', '{"a":1}', $message);
    }

    public function testStructureAllowsKeysItDoesNotName(): void
    {
        $this->response('{"data":[{"id":1,"extra":true},{"id":2}],"meta":{"page":{"at":null}},"more":1}')
            ->assertJsonStructure(['data' => ['*' => ['id']], 'meta' => ['page' => ['at']]])
            ->assertJsonStructure(['data' => [1 => ['id']]]);
    }

    public function testStructureOfEveryElementChecksNothingInAnEmptyList(): void
    {
        $this->response('{"data":[]}')->assertJsonStructure(['data' => ['*' => ['id']]]);
    }

    /**
     * @return array<string, array{string, array<array-key, mixed>, string}>
     */
    public static function otherStructures(): array
    {
        return [
            'missing key'                         => ['{"a":1}', ['a', 'b'], 'The JSON has no "b".'],
            'missing nested key'                  => ['{"a":{"b":{}}}', ['a' => ['b' => ['c']]], 'The JSON has no "a.b.c".'],
            'missing key that holds a structure'  => ['{"a":{}}', ['a' => ['b' => ['c']]], 'The JSON has no "a.b".'],
            'key missing in the second element'   => ['{"a":[{"id":1},{}]}', ['a' => ['*' => ['id']]], 'The JSON has no "a.1.id".'],
            'key missing after a list of keys'    => ['{"a":[{"id":1}]}', ['a' => ['*' => ['id']], 'z'], 'The JSON has no "z".'],
            'value where keys are expected'       => ['{"a":1}', ['a' => ['b']], 'The JSON has no object or list at "a".'],
            'element that is a value'             => ['{"a":[1]}', ['a' => ['*' => ['id']]], 'The JSON has no object or list at "a.0".'],
        ];
    }

    /**
     * @param array<array-key, mixed> $structure
     */
    #[DataProvider('otherStructures')]
    public function testStructureThatIsNotThereFailsWithItsPath(string $body, array $structure, string $expected): void
    {
        $message = $this->failureOf(fn () => $this->response($body)->assertJsonStructure($structure));

        $this->assertShows($expected, $body, $message);
    }

    public function testStructureWithAValueInsteadOfKeysIsRefused(): void
    {
        $inName = $this->assertThrows(
            InvalidArgumentException::class,
            fn () => $this->response('{"a":{"id":1}}')->assertJsonStructure(['a' => ['id' => 'int']]),
        );
        $inList = $this->assertThrows(
            InvalidArgumentException::class,
            fn () => $this->response('[1]')->assertJsonStructure([0]),
        );

        $this->assertSame('The structure at "a.id" must be a key name in a list or an array of keys.', $inName->getMessage());
        $this->assertSame('The structure at "0" must be a key name in a list or an array of keys.', $inList->getMessage());
    }
}
