<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Validation;

use Closure;
use InvalidArgumentException;
use Nyholm\Psr7\Stream;
use Nyholm\Psr7\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sloop\Tests\Support\ThrowsAssertions;
use Sloop\Tests\Unit\Validation\Stub\Payment;
use Sloop\Tests\Unit\Validation\Stub\Suit;
use Sloop\Validation\FieldRule;
use Sloop\Validation\Rule;
use Sloop\Validation\Validator;
use TypeError;

final class CandidateListTest extends TestCase
{
    use ThrowsAssertions;

    /**
     * @return array<string, array{Closure(): mixed, string}>
     */
    public static function emptyCandidates(): array
    {
        return [
            'in, alone'                => [static fn () => Rule::string()->in(['']), 'in() needs values that are not empty, got an empty string at position 0.'],
            'in, among others'         => [static fn () => Rule::string()->in(['a', '']), 'in() needs values that are not empty, got an empty string at position 1.'],
            'notIn, keyed by position' => [static fn () => Rule::string()->notIn(['x' => '']), 'notIn() needs values that are not empty, got an empty string at position 0.'],
        ];
    }

    /**
     * @param Closure(): mixed $declare
     */
    #[DataProvider('emptyCandidates')]
    public function testAnEmptyStringCandidateIsRefused(Closure $declare, string $message): void
    {
        $refused = $this->assertThrows(InvalidArgumentException::class, $declare);

        $this->assertSame($message, $refused->getMessage());
    }

    /**
     * @return array<string, array{Closure(): mixed, string}>
     */
    public static function candidatesOfAnotherType(): array
    {
        return [
            // @phpstan-ignore argument.type (the point of the test is that the type refuses it)
            'float in, numeric string'  => [static fn () => Rule::float()->in([1.5, '5']), 'in() needs ints or floats, got string at position 1.'],
            // @phpstan-ignore argument.type (the point of the test is that the type refuses it)
            'float notIn, bool'         => [static fn () => Rule::float()->notIn(['x' => true]), 'notIn() needs ints or floats, got bool at position 0.'],
            // @phpstan-ignore argument.type (the point of the test is that the type refuses it)
            'enum in, backing value'    => [static fn () => Rule::enum(Payment::class)->in(['cash']), 'in() needs cases of ' . Payment::class . ', got string at position 0.'],
            // @phpstan-ignore argument.type (the point of the test is that the type refuses it)
            'enum notIn, int'           => [static fn () => Rule::enum(Payment::class)->notIn([Payment::Cash, 1]), 'notIn() needs cases of ' . Payment::class . ', got int at position 1.'],
            // @phpstan-ignore argument.type (the point of the test is that the type refuses it)
            'enum in, pure enum case'   => [static fn () => Rule::enum(Payment::class)->in([Suit::Hearts]), 'in() needs cases of ' . Payment::class . ', got ' . Suit::class . ' at position 0.'],
            // @phpstan-ignore argument.type (the point of the test is that the type refuses it)
            'url, int'                  => [static fn () => Rule::string()->url(['https', 1]), 'url() needs strings, got int at position 1.'],
            // @phpstan-ignore argument.type (the point of the test is that the type refuses it)
            'chars, int'                => [static fn () => Rule::string()->chars([1]), 'chars() needs CharSet instances or strings, got int at position 0.'],
            // @phpstan-ignore argument.type (the point of the test is that the type refuses it)
            'notChars, null'            => [static fn () => Rule::string()->notChars(['a', null]), 'notChars() needs CharSet instances or strings, got null at position 1.'],
            // @phpstan-ignore argument.type (the point of the test is that the type refuses it)
            'minCharClasses, float'     => [static fn () => Rule::string()->minCharClasses(1, [1.5]), 'minCharClasses() needs CharSet instances or strings, got float at position 0.'],
            // @phpstan-ignore argument.type (the point of the test is that the type refuses it)
            'mimeTypes, int'            => [static fn () => Rule::file()->mimeTypes(['image/png', 1]), 'mimeTypes() needs strings, got int at position 1.'],
        ];
    }

    /**
     * @param Closure(): mixed $declare
     */
    #[DataProvider('candidatesOfAnotherType')]
    public function testACandidateOfAnotherTypeIsRefusedWithItsPosition(Closure $declare, string $message): void
    {
        $refused = $this->assertThrows(TypeError::class, $declare);

        $this->assertSame(TypeError::class, $refused::class);
        $this->assertSame($message, $refused->getMessage());
    }

    public function testKeyedSchemesAreReportedAsAList(): void
    {
        $result = new Validator(['a' => Rule::string()->url(['x' => 'https'])])->validate(['a' => 'ftp://example.com']);

        $this->assertSame(['https'], $result->errors()['a'][0]->params['schemes']);
    }

    public function testKeyedMediaTypesAreReportedAsAList(): void
    {
        $upload = new UploadedFile(Stream::create('plain text'), 10, UPLOAD_ERR_OK, 'upload.bin', 'text/plain');

        $result = new Validator(['a' => Rule::file()->mimeTypes(['x' => 'image/png'])])->validate(['a' => $upload]);

        $this->assertSame(['image/png'], $result->errors()['a'][0]->params['types']);
    }

    /**
     * @return array<string, array{Closure(): FieldRule<covariant mixed>, mixed, list<int|float|string>}>
     */
    public static function keyedCandidates(): array
    {
        $strings = ['x' => 'a', 'y' => 'b'];
        $numbers = [3 => 1, 7 => 2];
        $cases   = ['x' => Payment::Cash];

        return [
            'string in'    => [static fn () => Rule::string()->in($strings), 'z', ['a', 'b']],
            'string notIn' => [static fn () => Rule::string()->notIn($strings), 'a', ['a', 'b']],
            'int in'       => [static fn () => Rule::int()->in($numbers), 9, [1, 2]],
            'int notIn'    => [static fn () => Rule::int()->notIn($numbers), 1, [1, 2]],
            'float in'     => [static fn () => Rule::float()->in($numbers), 9.5, [1, 2]],
            'float notIn'  => [static fn () => Rule::float()->notIn($numbers), 1.0, [1, 2]],
            'enum in'      => [static fn () => Rule::enum(Payment::class)->in($cases), 'card', ['cash']],
            'enum notIn'   => [static fn () => Rule::enum(Payment::class)->notIn($cases), 'cash', ['cash']],
        ];
    }

    /**
     * @param Closure(): FieldRule<covariant mixed> $declare
     * @param list<int|float|string>                $values
     */
    #[DataProvider('keyedCandidates')]
    public function testKeyedCandidatesAreReportedAsAList(Closure $declare, mixed $input, array $values): void
    {
        $result = new Validator(['a' => $declare()])->validate(['a' => $input]);

        $this->assertSame($values, $result->errors()['a'][0]->params['values']);
    }
}
