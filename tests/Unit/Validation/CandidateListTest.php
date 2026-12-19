<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Validation;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sloop\Tests\Support\ThrowsAssertions;
use Sloop\Tests\Unit\Validation\Stub\Payment;
use Sloop\Validation\FieldRule;
use Sloop\Validation\Rule;
use Sloop\Validation\Validator;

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
