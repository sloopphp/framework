<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Validation;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sloop\Tests\Support\ThrowsAssertions;
use Sloop\Validation\Rule;
use Sloop\Validation\Validator;

final class UnreachableValueTest extends TestCase
{
    use ThrowsAssertions;

    /**
     * @return array<string, array{Closure(): mixed, string}>
     */
    public static function refusedDefaults(): array
    {
        $string = 'The default of string() must be valid UTF-8.';

        return [
            'string, invalid UTF-8'          => [static fn () => Rule::string()->default("\xC3("), $string],
            'string, surrogate'              => [static fn () => Rule::string()->default("\xED\xA0\x80"), $string],
            'string in a list default'       => [static fn () => Rule::list(Rule::string())->default(["\xC3("]), 'The default of list() cannot hold its element at position 0: ' . $string],
            'string in a shape default'      => [static fn () => Rule::shape(['k' => Rule::string()])->default(['k' => "\xC3("]), 'The default of shape() cannot hold its value for "k": ' . $string],
            'float, NAN'                     => [static fn () => Rule::float()->default(NAN), 'The default of float() must be a finite number, got NAN.'],
            'float, INF'                     => [static fn () => Rule::float()->default(INF), 'The default of float() must be a finite number, got INF.'],
            'float, -INF'                    => [static fn () => Rule::float()->default(-INF), 'The default of float() must be a finite number, got -INF.'],
            'float in a list default'        => [static fn () => Rule::list(Rule::float())->default([INF]), 'The default of list() cannot hold its element at position 0: The default of float() must be a finite number, got INF.'],
            'float in a shape default'       => [static fn () => Rule::shape(['k' => Rule::float()])->default(['k' => NAN]), 'The default of shape() cannot hold its value for "k": The default of float() must be a finite number, got NAN.'],
        ];
    }

    /**
     * @param Closure(): mixed $declare
     */
    #[DataProvider('refusedDefaults')]
    public function testADefaultNoInputCanGiveIsRefused(Closure $declare, string $message): void
    {
        $refused = $this->assertThrows(InvalidArgumentException::class, $declare);

        $this->assertSame($message, $refused->getMessage());
    }

    /**
     * @return array<string, array{Closure(): mixed, string}>
     */
    public static function refusedConditionValues(): array
    {
        return [
            'string, invalid UTF-8' => [static fn () => new Validator(['a' => Rule::string(), 'b' => Rule::string()->requiredIf('a', ['ok', "\xC3("])]), 'requiredIf'],
            'string in when()'      => [static fn () => new Validator(['a' => Rule::string(), 'b' => Rule::string()->when('a', "\xC3(", static fn ($rule) => $rule->maxLength(1))]), 'when'],
            'float, NAN'            => [static fn () => new Validator(['a' => Rule::float(), 'b' => Rule::string()->requiredIf('a', NAN)]), 'requiredIf'],
            'float, INF in when()'  => [static fn () => new Validator(['a' => Rule::float(), 'b' => Rule::string()->when('a', INF, static fn ($rule) => $rule->maxLength(1))]), 'when'],
            'added by with()'       => [static fn () => new Validator(['a' => Rule::float()])->with('b', Rule::string()->requiredIf('a', -INF)), 'requiredIf'],
        ];
    }

    /**
     * @param Closure(): mixed $declare
     */
    #[DataProvider('refusedConditionValues')]
    public function testAConditionValueTheNamedFieldNeverHoldsIsRefused(Closure $declare, string $method): void
    {
        $refused = $this->assertThrows(InvalidArgumentException::class, $declare);

        $this->assertStringContainsString('in ' . $method . '(), which that field never holds.', $refused->getMessage());
    }

    public function testAnEmptyStringStaysAValueAConditionCanCompareWith(): void
    {
        $result = new Validator(['a' => Rule::string()->default(''), 'b' => Rule::string()->requiredIf('a', '')])->validate([]);

        $this->assertTrue($result->failed());
        $this->assertArrayHasKey('b', $result->errors());
    }
}
