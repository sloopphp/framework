<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Validation;

use BcMath\Number;
use Closure;
use DateTime;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sloop\Support\TimeOfDay;
use Sloop\Tests\Support\ThrowsAssertions;
use Sloop\Tests\Unit\Validation\Stub\Payment;
use Sloop\Tests\Unit\Validation\Stub\Priority;
use Sloop\Validation\ArraySanitize;
use Sloop\Validation\FieldRule;
use Sloop\Validation\Rule;
use Sloop\Validation\ValidationError;
use Sloop\Validation\Validator;
use UnexpectedValueException;

final class ArrayRuleTest extends TestCase
{
    use ThrowsAssertions;
    use ValidatesOneField;

    private function assertSameValue(mixed $expected, mixed $actual): void
    {
        // assertEquals() reads a Number and a string, or 3 and '3', as equal,
        // so the types are compared on their own.
        $this->assertEquals($expected, $actual);
        $this->assertSame(self::typesOf($expected), self::typesOf($actual));
    }

    private static function typesOf(mixed $value): mixed
    {
        return \is_array($value) ? array_map(self::typesOf(...), $value) : get_debug_type($value);
    }

    // ---------------------------------------------------------------
    // Rule::array() — the value is an array, whatever it holds
    // ---------------------------------------------------------------

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function acceptedArrays(): iterable
    {
        yield 'list' => [[1, 'two', null]];
        yield 'map' => [['a' => 1]];
        yield 'empty' => [[]];
        yield 'nested' => [[['a']]];
    }

    #[DataProvider('acceptedArrays')]
    public function testArrayAcceptsAnyArrayAndKeepsItAsItIs(mixed $input): void
    {
        $this->assertSame($input, self::valueOf(Rule::array(), $input));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function rejectedArrays(): iterable
    {
        yield 'int' => [1];
        yield 'string' => ['a'];
        yield 'bool' => [true];
        yield 'float' => [1.5];
        yield 'object' => [new \stdClass()];
    }

    #[DataProvider('rejectedArrays')]
    public function testArrayRejectsWhatIsNotAnArray(mixed $input): void
    {
        $this->assertSame(['array'], self::failedRules(Rule::array(), $input));
    }

    public function testArrayReportsTheTypeFailureWithTheDefaultMessage(): void
    {
        self::assertErrorSame(
            new ValidationError('array', [], 'The v field must be an array.'),
            self::onlyError(Rule::array(), 'no'),
        );
    }

    // ---------------------------------------------------------------
    // Emptiness: [] is a value, a missing key is not
    // ---------------------------------------------------------------

    public function testRequiredLetsAnEmptyArrayThroughBecauseItIsAValue(): void
    {
        $this->assertSame([], self::valueOf(Rule::array()->required(), []));
    }

    public function testRequiredFailsOnAMissingKey(): void
    {
        $this->assertSame(['required'], self::failedRules(Rule::array()->required(), null));
    }

    public function testAMissingKeyYieldsNullWhenNoDefaultIsDeclared(): void
    {
        $this->assertNull(self::valueOf(Rule::array(), null));
    }

    public function testAMissingKeyYieldsTheDeclaredDefault(): void
    {
        $this->assertSame(['a'], self::valueOf(Rule::array()->default(['a']), null));
    }

    public function testAnEmptyArrayCanBeTheDeclaredDefault(): void
    {
        $this->assertSame([], self::valueOf(Rule::list(Rule::int())->maxCount(100)->default([]), null));
    }

    public function testMinCountIsWhatRejectsAnEmptyArray(): void
    {
        $this->assertSame(['minCount'], self::failedRules(Rule::array()->minCount(1), []));
    }

    // ---------------------------------------------------------------
    // Count rules
    // ---------------------------------------------------------------

    public function testMinCountCountsTheElements(): void
    {
        $rule = Rule::array()->minCount(2);

        $this->assertSame([], self::failedRules($rule, [1, 2]));
        $this->assertSame(['minCount'], self::failedRules($rule, [1]));
    }

    public function testMaxCountCountsTheElements(): void
    {
        $rule = Rule::array()->maxCount(2);

        $this->assertSame([], self::failedRules($rule, [1, 2]));
        $this->assertSame(['maxCount'], self::failedRules($rule, [1, 2, 3]));
    }

    public function testBetweenCountAcceptsBothBoundsAndRejectsOutsideThem(): void
    {
        $rule = Rule::array()->betweenCount(1, 2);

        $this->assertSame([], self::failedRules($rule, [1]));
        $this->assertSame([], self::failedRules($rule, [1, 2]));
        $this->assertSame(['betweenCount'], self::failedRules($rule, []));
        $this->assertSame(['betweenCount'], self::failedRules($rule, [1, 2, 3]));
    }

    public function testExactCountCountsTheElements(): void
    {
        $rule = Rule::array()->exactCount(2);

        $this->assertSame([], self::failedRules($rule, [1, 2]));
        $this->assertSame(['exactCount'], self::failedRules($rule, [1]));
    }

    public function testACountFailureStopsBeforeTheElementsAreValidated(): void
    {
        $rule   = Rule::list(Rule::int())->maxCount(1);
        $errors = new Validator(['v' => $rule])->validate(['v' => ['x', 'y', 'z']])->errors();

        $this->assertSame(['v'], array_keys($errors));
        $this->assertSame(['maxCount'], array_map(static fn (ValidationError $e): string => $e->rule, $errors['v']));
    }

    public function testAPassingCountStillValidatesTheElements(): void
    {
        $errors = new Validator(['v' => Rule::list(Rule::int())->maxCount(5)])->validate(['v' => ['x', 'y', 'z']])->errors();

        $this->assertSame(['v.0', 'v.1', 'v.2'], array_keys($errors));
    }

    public function testEveryCountRuleRunsEvenAfterOneOfThemFails(): void
    {
        $rule = Rule::array()->exactCount(2)->minCount(4)->maxCount(0);

        $this->assertSame(['exactCount', 'minCount', 'maxCount'], self::failedRules($rule, [1]));
    }

    public function testACountFailureStopsAComparisonFromRunning(): void
    {
        $validator = new Validator([
            'a' => Rule::array()->maxCount(1)->same('b'),
            'b' => Rule::array(),
        ]);

        $errors = $validator->validate(['a' => [1, 2], 'b' => ['different']])->errors();

        $this->assertSame(['maxCount'], array_map(static fn (ValidationError $e): string => $e->rule, $errors['a']));
    }

    public function testACountRuleLeavesTheRuleItWasCalledOnUnchanged(): void
    {
        $base = Rule::array();

        $this->assertSame(['maxCount'], self::failedRules($base->maxCount(1), [1, 2, 3]));
        $this->assertSame([], self::failedRules($base, [1, 2, 3]));
    }

    public function testCountRulesCountTheKeysOfAMapToo(): void
    {
        $this->assertSame([], self::failedRules(Rule::array()->exactCount(2), ['a' => 1, 'b' => 2]));
    }

    public function testACountOfZeroIsAccepted(): void
    {
        $this->assertSame([], self::failedRules(Rule::array()->minCount(0), []));
        $this->assertSame([], self::failedRules(Rule::array()->maxCount(0), []));
        $this->assertSame([], self::failedRules(Rule::array()->exactCount(0), []));
        $this->assertSame([], self::failedRules(Rule::array()->betweenCount(0, 1), []));
    }

    public function testBetweenCountAcceptsTheSameValueForBothBounds(): void
    {
        $this->assertSame([], self::failedRules(Rule::array()->betweenCount(2, 2), [1, 2]));
    }

    /**
     * @return iterable<string, array{FieldRule<covariant mixed>, mixed, ValidationError}>
     */
    public static function countFailures(): iterable
    {
        yield 'minCount' => [
            Rule::array()->minCount(2),
            [1],
            new ValidationError('minCount', ['min' => 2], 'The v field must have at least 2 items.'),
        ];
        yield 'maxCount' => [
            Rule::array()->maxCount(1),
            [1, 2],
            new ValidationError('maxCount', ['max' => 1], 'The v field must not have more than 1 item.'),
        ];
        yield 'betweenCount' => [
            Rule::array()->betweenCount(2, 3),
            [1],
            new ValidationError('betweenCount', ['min' => 2, 'max' => 3], 'The v field must have between 2 and 3 items.'),
        ];
        yield 'exactCount' => [
            Rule::array()->exactCount(2),
            [1],
            new ValidationError('exactCount', ['count' => 2], 'The v field must have exactly 2 items.'),
        ];
    }

    /**
     * @param FieldRule<covariant mixed> $rule
     */
    #[DataProvider('countFailures')]
    public function testACountFailureCarriesItsBoundsAsParameters(
        FieldRule $rule,
        mixed $input,
        ValidationError $expected,
    ): void {
        self::assertErrorSame($expected, self::onlyError($rule, $input));
    }

    /**
     * @return iterable<string, array{Closure(): mixed, string}>
     */
    public static function rejectedCountArguments(): iterable
    {
        yield 'negative min' => [static fn (): mixed => Rule::array()->minCount(-1), 'minCount() needs a count of 0 or more, got -1.'];
        yield 'negative max' => [static fn (): mixed => Rule::array()->maxCount(-1), 'maxCount() needs a count of 0 or more, got -1.'];
        yield 'negative between' => [static fn (): mixed => Rule::array()->betweenCount(-1, 2), 'betweenCount() needs a count of 0 or more, got -1.'];
        yield 'reversed between' => [static fn (): mixed => Rule::array()->betweenCount(3, 2), 'betweenCount() needs min <= max, got 3 and 2.'];
        yield 'negative exact' => [static fn (): mixed => Rule::array()->exactCount(-1), 'exactCount() needs a count of 0 or more, got -1.'];
    }

    /**
     * @param Closure(): mixed $declare
     */
    #[DataProvider('rejectedCountArguments')]
    public function testACountRuleRefusesAnImpossibleBound(Closure $declare, string $message): void
    {
        $this->assertSame($message, $this->assertThrows(InvalidArgumentException::class, $declare)->getMessage());
    }

    // ---------------------------------------------------------------
    // distinct()
    // ---------------------------------------------------------------

    public function testDistinctFailsOnceOnTheListWhenTwoElementsAreTheSame(): void
    {
        self::assertErrorSame(
            new ValidationError('distinct', [], 'The v field has a duplicate value.'),
            self::onlyError(Rule::list(Rule::string())->maxCount(100)->distinct(), ['a', 'b', 'a', 'b']),
        );
        $this->assertSame([], self::failedRules(Rule::list(Rule::string())->maxCount(100)->distinct(), ['a', 'b']));
    }

    public function testDistinctComparesTheElementsAfterTheyAreGivenTheirType(): void
    {
        $this->assertSame(['distinct'], self::failedRules(Rule::list(Rule::int())->maxCount(100)->distinct(), [1, '1']));
        $this->assertSame([], self::failedRules(Rule::array()->distinct(), [1, '1']));
        $this->assertSame(['distinct'], self::failedRules(Rule::array()->distinct(), [1, 1]));
    }

    public function testDistinctComparesDatesByTheInstantTheyName(): void
    {
        $rule = Rule::list(Rule::dateTime())->maxCount(100)->distinct();

        $this->assertSame(['distinct'], self::failedRules($rule, ['2026-01-01T09:00:00+09:00', '2026-01-01T00:00:00Z']));
        $this->assertSame([], self::failedRules($rule, ['2026-01-01T09:00:00+09:00', '2026-01-01T09:00:00Z']));
    }

    public function testDistinctComparesDecimalsByTheirNormalizedDigits(): void
    {
        $this->assertSame(['distinct'], self::failedRules(Rule::list(Rule::decimal(5, 2))->maxCount(100)->distinct(), ['1.5', '1.50']));
    }

    public function testDistinctDoesNotCompareEmptyElements(): void
    {
        $this->assertSame([], self::failedRules(Rule::list(Rule::string())->maxCount(100)->distinct(), ['a', '', null]));
        $this->assertSame([], self::failedRules(Rule::array()->distinct(), ['a', '', '', null, null]));
        $this->assertSame(['distinct'], self::failedRules(Rule::array()->distinct(), [0, '0', 0]));
    }

    public function testDistinctDoesNotRunWhenAnElementFailed(): void
    {
        $this->assertSame([], self::failedRules(Rule::list(Rule::int())->maxCount(100)->distinct(), ['x', 'x']));
    }

    public function testDistinctComparesNestedArraysByTheirContents(): void
    {
        $this->assertSame(['distinct'], self::failedRules(Rule::array()->distinct(), [['a' => 1], ['a' => 1]]));
        $this->assertSame([], self::failedRules(Rule::array()->distinct(), [['a' => 1], ['a' => '1']]));
    }

    public function testDistinctComparesDatesNestedInAListOrAShape(): void
    {
        $this->assertSame(['distinct'], self::failedRules(Rule::list(Rule::list(Rule::date())->maxCount(100))->maxCount(100)->distinct(), [['2026-01-01'], ['2026-01-01']]));
        $this->assertSame(['distinct'], self::failedRules(Rule::list(Rule::shape(['d' => Rule::date()]))->maxCount(100)->distinct(), [['d' => '2026-01-01'], ['d' => '2026-01-01']]));
        $this->assertSame([], self::failedRules(Rule::list(Rule::shape(['d' => Rule::date()]))->maxCount(100)->distinct(), [['d' => '2026-01-01'], ['d' => '2026-01-02']]));
    }

    public function testDistinctDoesNotCompareAnEmptyElementThatTakesTheElementDefault(): void
    {
        $this->assertSame([], self::failedRules(Rule::list(Rule::string()->default('x'))->maxCount(100)->distinct(), ['', '']));
        $this->assertSame(['distinct'], self::failedRules(Rule::list(Rule::string()->default('x'))->maxCount(100)->distinct(), ['x', 'x']));
    }

    public function testDistinctUsesItsOwnMessage(): void
    {
        $this->assertSame('vの値が重複しています', self::onlyError(Rule::list(Rule::string())->maxCount(100)->distinct('{label}の値が重複しています'), ['a', 'a'])->message);
    }

    public function testDistinctRefusesAMalformedMessage(): void
    {
        $this->assertThrows(InvalidArgumentException::class, static fn () => Rule::list(Rule::string())->distinct("'{label}'"));
    }

    public function testDistinctDoesNotRunWhenACountRuleFailed(): void
    {
        $this->assertSame(['maxCount'], self::failedRules(Rule::list(Rule::string())->maxCount(1)->distinct(), ['a', 'a']));
    }

    public function testSameComparesDatesInListsByTheInstantTheyName(): void
    {
        $validator = new Validator([
            'a' => Rule::list(Rule::dateTime())->maxCount(100),
            'b' => Rule::list(Rule::dateTime())->maxCount(100)->same('a'),
        ]);

        $this->assertSame([], $validator->validate(['a' => ['2026-01-01T09:00:00+09:00'], 'b' => ['2026-01-01T00:00:00Z']])->errors());
    }

    public function testDistinctLeavesTheRuleItWasCalledOnUnchanged(): void
    {
        $rule = Rule::list(Rule::string())->maxCount(100);
        (void) $rule->distinct();

        $this->assertSame([], self::failedRules($rule, ['a', 'a']));
    }

    public function testDistinctRefusesAListOfFiles(): void
    {
        $e = $this->assertThrows(InvalidArgumentException::class, static fn () => Rule::list(Rule::file())->distinct());

        $this->assertSame('distinct() cannot compare the elements of this list: no two inputs can share their value.', $e->getMessage());
    }

    // ---------------------------------------------------------------
    // Rule::list() — every element has the same type
    // ---------------------------------------------------------------

    public function testListValidatesEveryElement(): void
    {
        $this->assertSame([1, 2], self::valueOf(Rule::list(Rule::int())->maxCount(100), ['1', '2']));
    }

    public function testListReportsTheFailingElementUnderItsIndex(): void
    {
        $errors = new Validator(['v' => Rule::list(Rule::int())->maxCount(100)])->validate(['v' => [1, 'x']])->errors();

        $this->assertSame(['v.1'], array_keys($errors));
        self::assertErrorSame(new ValidationError('int', [], 'The 1 field must be an integer.'), $errors['v.1'][0]);
    }

    public function testListReportsEveryFailingElementRatherThanStoppingAtTheFirst(): void
    {
        $errors = new Validator(['v' => Rule::list(Rule::int())->maxCount(100)])->validate(['v' => ['x', 2, 'y']])->errors();

        $this->assertSame(['v.0', 'v.2'], array_keys($errors));
    }

    public function testListRunsEveryRuleOfTheElement(): void
    {
        $errors = new Validator(['v' => Rule::list(Rule::int()->min(10)->max(5))->maxCount(100)])->validate(['v' => [7]])->errors();

        $this->assertSame(['min', 'max'], array_map(static fn (ValidationError $e): string => $e->rule, $errors['v.0']));
    }

    public function testListRenumbersTheValidatedValue(): void
    {
        $this->assertSame([1, 2], self::valueOf(Rule::list(Rule::int())->maxCount(100), [3 => '1', 9 => '2']));
    }

    public function testListCountsPositionsWhateverKeysTheInputCameUnder(): void
    {
        $errors = new Validator(['v' => Rule::list(Rule::int())->maxCount(100)])->validate(['v' => ['a' => 1, 'b' => 'x']])->errors();

        $this->assertSame(['v.1'], array_keys($errors));
    }

    public function testAnInputKeyReachesNeitherTheErrorNorTheMessage(): void
    {
        $hostile = '<script>alert(1)</script>';
        $errors  = new Validator(['v' => Rule::list(Rule::string()->minLength(3))->maxCount(100)])
            ->validate(['v' => [$hostile => 'x']])
            ->errors();

        $this->assertSame(['v.0'], array_keys($errors));
        $this->assertSame('The 0 field must be at least 3 characters.', $errors['v.0'][0]->message);
    }

    public function testListDropsTheWholeFieldFromTheValuesWhenAnElementFails(): void
    {
        $result = new Validator(['v' => Rule::list(Rule::int())->maxCount(100)])->validate(['v' => [1, 'x']]);

        $this->assertSame([], $result->values());
    }

    public function testACountRuleSeesTheArrayTheSanitizersProduced(): void
    {
        $rule = Rule::list(Rule::int(), ArraySanitize::RemoveEmpty)->maxCount(100)->minCount(2);

        $this->assertSame(['minCount'], self::failedRules($rule, [1, null, '']));
    }

    public function testAnEmptyElementOfAListTakesItsDeclaredDefault(): void
    {
        $this->assertSame([1, 0], self::valueOf(Rule::list(Rule::int()->default(0))->maxCount(100), [1, null]));
    }

    // ---------------------------------------------------------------
    // Rule::shape() — each key has its own type
    // ---------------------------------------------------------------

    public function testShapeValidatesEachDeclaredKey(): void
    {
        $rule = Rule::shape(['name' => Rule::string(), 'age' => Rule::int()]);

        $this->assertSame(['name' => 'a', 'age' => 7], self::valueOf($rule, ['name' => 'a', 'age' => '7']));
    }

    public function testShapeReportsTheFailingKeyUnderItsName(): void
    {
        $rule   = Rule::shape(['price' => Rule::int()]);
        $errors = new Validator(['v' => $rule])->validate(['v' => ['price' => 'x']])->errors();

        $this->assertSame(['v.price'], array_keys($errors));
        self::assertErrorSame(new ValidationError('int', [], 'The price field must be an integer.'), $errors['v.price'][0]);
    }

    public function testShapeDropsTheKeysItDoesNotDeclare(): void
    {
        $rule = Rule::shape(['a' => Rule::int()]);

        $this->assertSame(['a' => 1], self::valueOf($rule, ['a' => '1', 'b' => 'ignored']));
    }

    public function testShapeRefusesToBeDeclaredWithNoKey(): void
    {
        $this->assertSame(
            'shape() needs at least one key.',
            $this->assertThrows(InvalidArgumentException::class, static fn (): mixed => Rule::shape([]))->getMessage(),
        );
    }

    public function testShapeResolvesAComparisonBetweenItsOwnKeys(): void
    {
        $rule      = Rule::shape([
            'password' => Rule::string(),
            'confirm'  => Rule::string()->same('password'),
        ]);
        $validator = new Validator(['v' => $rule]);

        $this->assertFalse($validator->validate(['v' => ['password' => 'a', 'confirm' => 'a']])->failed());

        $errors = $validator->validate(['v' => ['password' => 'a', 'confirm' => 'b']])->errors();
        $this->assertSame(['v.confirm'], array_keys($errors));
        self::assertErrorSame(
            new ValidationError('same', ['other' => 'password'], 'The confirm field must match password.'),
            $errors['v.confirm'][0],
        );
    }

    public function testAComparisonInsideAShapeNamesTheLabelOfTheKeyItComparesWith(): void
    {
        $rule   = Rule::shape([
            'password' => Rule::string()->label('the password'),
            'confirm'  => Rule::string()->same('password'),
        ]);
        $errors = new Validator(['v' => $rule])->validate(['v' => ['password' => 'a', 'confirm' => 'b']])->errors();

        $this->assertSame('The confirm field must match the password.', $errors['v.confirm'][0]->message);
    }

    public function testShapeRefusesAComparisonNamingAKeyItDoesNotDeclare(): void
    {
        $this->assertSame(
            'Field "confirm" compares with "password", which has no rule.',
            $this->assertThrows(
                InvalidArgumentException::class,
                static fn (): mixed => Rule::shape(['confirm' => Rule::string()->same('password')]),
            )->getMessage(),
        );
    }

    // ---------------------------------------------------------------
    // Nesting
    // ---------------------------------------------------------------

    public function testAListOfShapesKeysTheErrorByTheWholePath(): void
    {
        $rule   = Rule::list(Rule::shape(['price' => Rule::int()]))->maxCount(100);
        $errors = new Validator(['items' => $rule])->validate(['items' => [['price' => 1], ['price' => 'x']]])->errors();

        $this->assertSame(['items.1.price'], array_keys($errors));
        self::assertErrorSame(
            new ValidationError('int', [], 'The price field must be an integer.'),
            $errors['items.1.price'][0],
        );
    }

    public function testAShapeOfListsKeysTheErrorByTheWholePath(): void
    {
        $rule   = Rule::shape(['tags' => Rule::list(Rule::int())->maxCount(100)]);
        $errors = new Validator(['v' => $rule])->validate(['v' => ['tags' => ['x']]])->errors();

        $this->assertSame(['v.tags.0'], array_keys($errors));
    }

    public function testNestingHasNoDeclaredLimit(): void
    {
        $rule   = Rule::list(Rule::list(Rule::list(Rule::int())->maxCount(100))->maxCount(100))->maxCount(100);
        $errors = new Validator(['v' => $rule])->validate(['v' => [[[1, 'x']]]])->errors();

        $this->assertSame(['v.0.0.1'], array_keys($errors));
    }

    public function testTheLabelOfAnElementReplacesItsStepOfThePath(): void
    {
        $rule   = Rule::list(Rule::shape(['price' => Rule::int()->label('unit price')]))->maxCount(100)->label('order lines');
        $errors = new Validator(['items' => $rule])->validate(['items' => [['price' => 'x']]])->errors();

        $this->assertSame(['items.0.price'], array_keys($errors));
        $this->assertSame('The unit price field must be an integer.', $errors['items.0.price'][0]->message);
    }

    public function testTheLabelOfAListElementNamesItInTheMessage(): void
    {
        $rule   = Rule::list(Rule::string()->label('tag')->minLength(3))->maxCount(100);
        $errors = new Validator(['v' => $rule])->validate(['v' => ['ok!', 'ab']])->errors();

        $this->assertSame(['v.1'], array_keys($errors));
        $this->assertSame('The tag field must be at least 3 characters.', $errors['v.1'][0]->message);
    }

    public function testAListElementWithoutALabelIsNamedByItsIndex(): void
    {
        $errors = new Validator(['v' => Rule::list(Rule::int())->maxCount(100)])->validate(['v' => ['x']])->errors();

        $this->assertSame('The 0 field must be an integer.', $errors['v.0'][0]->message);
    }

    public function testTheMessageOfAnElementAppliesToItsOwnFailures(): void
    {
        $rule   = Rule::list(Rule::int()->message('Every quantity has to be a whole number.'))->maxCount(100);
        $errors = new Validator(['v' => $rule])->validate(['v' => ['x']])->errors();

        $this->assertSame('Every quantity has to be a whole number.', $errors['v.0'][0]->message);
    }

    public function testAShapeRefusesAnEmptyKeyEvenWithALabel(): void
    {
        $this->assertSame(
            'shape() needs named keys, and one key is empty, which messages and error keys cannot show; give the key a name.',
            $this->assertThrows(
                InvalidArgumentException::class,
                static fn (): mixed => Rule::shape(['a' => Rule::int(), '' => Rule::int()->label('Count')]),
            )->getMessage(),
        );
    }

    public function testAShapeRefusesAKeyInInvalidUtf8(): void
    {
        $this->assertSame(
            'shape() needs keys in valid UTF-8, got invalid UTF-8 at position 1.',
            $this->assertThrows(
                InvalidArgumentException::class,
                static fn (): mixed => Rule::shape(['a' => Rule::int(), "b\xFF" => Rule::int()->label('B')]),
            )->getMessage(),
        );
    }

    public function testAShapeRefusesAKeyThatIsNotAName(): void
    {
        $this->assertSame(
            'shape() needs named keys, and 0 is a number: PHP turns a numeric key into an int, which cannot name a field.',
            $this->assertThrows(
                InvalidArgumentException::class,
                static fn (): mixed => Rule::shape(['0' => Rule::int()]),
            )->getMessage(),
        );
    }

    public function testAnElementOfAListCannotCompareWithAnotherField(): void
    {
        $this->assertSame(
            'The element of list() cannot compare with another field: there is no set of siblings to name.',
            $this->assertThrows(
                InvalidArgumentException::class,
                static fn (): mixed => Rule::list(Rule::string()->same('other')),
            )->getMessage(),
        );
    }

    public function testTheMessageOfOneRuleWinsOverTheMessageOfTheElement(): void
    {
        $rule   = Rule::list(Rule::int()->min(10, 'At least ten.')->message('Not a whole number.'))->maxCount(100);
        $errors = new Validator(['v' => $rule])->validate(['v' => [1]])->errors();

        $this->assertSame('At least ten.', $errors['v.0'][0]->message);
    }

    public function testAShapeHoldsEveryDeclaredKeyWhetherOrNotItCameIn(): void
    {
        $rule = Rule::shape(['a' => Rule::int(), 'b' => Rule::int()]);

        $this->assertSame(['a' => 1, 'b' => null], self::valueOf($rule, ['a' => 1]));
    }

    public function testAKeyOfAShapeThatWasNotSubmittedTakesItsDeclaredDefault(): void
    {
        $rule = Rule::shape(['a' => Rule::int(), 'b' => Rule::int()->default(0)]);

        $this->assertSame(['a' => 1, 'b' => 0], self::valueOf($rule, ['a' => 1]));
    }

    public function testTheDefaultOfAListMustBeAList(): void
    {
        $this->assertSame(
            'The default of list() must be a list, and this one has other keys.',
            $this->assertThrows(
                InvalidArgumentException::class,
                static fn (): mixed => Rule::list(Rule::int())->default(['k' => 1]),
            )->getMessage(),
        );
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function elementsSayingNothing(): iterable
    {
        yield 'element set to null' => [null];
        yield 'element set to the empty string' => [''];
    }

    #[DataProvider('elementsSayingNothing')]
    public function testADefaultSayingNothingForARequiredElementIsRefused(mixed $element): void
    {
        $this->assertSame(
            'The default of list() has no value at position 1, which is required.',
            $this->assertThrows(
                InvalidArgumentException::class,
                static fn (): mixed => Rule::list(Rule::int()->required())->default([1, $element]),
            )->getMessage(),
        );
    }

    #[DataProvider('elementsSayingNothing')]
    public function testADefaultSayingNothingForAnElementGivesWhatValidatingWouldHaveGiven(mixed $element): void
    {
        $viaDefault = self::valueOf(Rule::list(Rule::int()->default(5))->maxCount(100)->default([$element, 1]), null);
        $viaInput   = self::valueOf(Rule::list(Rule::int()->default(5))->maxCount(100), [$element, 1]);

        $this->assertSame($viaInput, $viaDefault);
        $this->assertSame([5, 1], $viaDefault);
    }

    public function testAListInsideTheDefaultOfAShapeFillsItsEmptyElements(): void
    {
        $rule = Rule::shape(['l' => Rule::list(Rule::int()->default(7))->maxCount(100)])->default(['l' => [1, null]]);

        $this->assertSame(['l' => [1, 7]], self::valueOf($rule, null));
    }

    public function testAListInsideTheDefaultOfAShapeRefusesAnEmptyRequiredElement(): void
    {
        $this->assertSame(
            'The default of shape() cannot hold its value for "l": The default of list() has no value at position 1, which is required.',
            $this->assertThrows(
                InvalidArgumentException::class,
                static fn (): mixed => Rule::shape(['l' => Rule::list(Rule::int()->required())])->default(['l' => [1, null]]),
            )->getMessage(),
        );
    }

    public function testAnEmptyElementOfADefaultStaysNullWhenTheElementDeclaresNoDefault(): void
    {
        $this->assertSame([null, 1], self::valueOf(Rule::list(Rule::int())->maxCount(100)->default([null, 1]), null));
    }

    public function testTheDefaultOfAListKeepsTheElementsThatOnlyLookEmpty(): void
    {
        $this->assertSame([0], self::valueOf(Rule::list(Rule::int()->default(5))->maxCount(100)->default([0]), null));
        $this->assertSame([false], self::valueOf(Rule::list(Rule::bool()->required())->maxCount(100)->default([false]), null));
    }

    public function testTheDefaultOfAShapeFillsInTheKeysItLeavesOut(): void
    {
        $rule = Rule::shape(['a' => Rule::int(), 'b' => Rule::int()])->default(['a' => 1]);

        $this->assertSame(['a' => 1, 'b' => null], self::valueOf($rule, null));
    }

    public function testAKeyLeftOutOfTheDefaultTakesItsOwnDefault(): void
    {
        $rule = Rule::shape(['a' => Rule::int(), 'b' => Rule::int()->default(0)])->default(['a' => 1]);

        $this->assertSame(['a' => 1, 'b' => 0], self::valueOf($rule, null));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function defaultsSayingNothing(): iterable
    {
        yield 'key left out' => [[]];
        yield 'key set to null' => [['a' => null]];
        yield 'key set to the empty string' => [['a' => '']];
    }

    /**
     * @param array<string, mixed> $default
     */
    #[DataProvider('defaultsSayingNothing')]
    public function testADefaultSayingNothingForARequiredKeyIsRefused(array $default): void
    {
        $this->assertSame(
            'The default of shape() has no value for "a", which is required.',
            $this->assertThrows(
                InvalidArgumentException::class,
                static fn (): mixed => Rule::shape(['a' => Rule::string()->required()])->default($default),
            )->getMessage(),
        );
    }

    /**
     * @param array<string, mixed> $default
     */
    #[DataProvider('defaultsSayingNothing')]
    public function testADefaultSayingNothingForAKeyGivesWhatValidatingWouldHaveGiven(array $default): void
    {
        $fields = ['a' => Rule::string()->default('d'), 'b' => Rule::string()];

        $viaDefault = self::valueOf(Rule::shape($fields)->default($default), null);
        $viaInput   = self::valueOf(Rule::shape($fields), $default);

        $this->assertSame($viaInput, $viaDefault);
        $this->assertSame(['a' => 'd', 'b' => null], $viaDefault);
    }

    public function testTheDefaultOfAShapeMayHoldTheKeysThatAreRequired(): void
    {
        $rule = Rule::shape([
            'a' => Rule::string(),
            'b' => Rule::string()->required(),
        ])->default(['a' => 'x', 'b' => 'y']);

        $this->assertSame(['a' => 'x', 'b' => 'y'], self::valueOf($rule, null));
    }

    public function testADefaultKeepsTheValuesThatOnlyLookEmpty(): void
    {
        $rule = Rule::shape(['a' => Rule::bool(), 'b' => Rule::int()])->default(['a' => false, 'b' => 0]);

        $this->assertSame(['a' => false, 'b' => 0], self::valueOf($rule, null));
    }

    public function testTheDefaultOfAShapeCannotHoldAnUndeclaredKey(): void
    {
        $this->assertSame(
            'The default of shape() holds keys it does not declare: zzz.',
            $this->assertThrows(
                InvalidArgumentException::class,
                static fn (): mixed => Rule::shape(['a' => Rule::int()])->default(['zzz' => 1]),
            )->getMessage(),
        );
    }

    public function testAKeyOfADefaultIsReducedByTheRuleOfThatKey(): void
    {
        $rule = Rule::shape(['d' => Rule::date('Y-m')])->default(['d' => new DateTimeImmutable('2026-03-15')]);

        $value = self::valueOf($rule, null);
        $this->assertIsArray($value);
        $date = $value['d'];
        $this->assertInstanceOf(DateTimeImmutable::class, $date);
        $this->assertSame('2026-03-01', $date->format('Y-m-d'));
    }

    public function testAnElementOfADefaultIsReducedByTheElementRule(): void
    {
        $rule = Rule::list(Rule::date('Y-m'))->maxCount(100)->default([
            new DateTimeImmutable('2026-03-15'),
            new DateTimeImmutable('2026-04-20'),
        ]);

        $value = self::valueOf($rule, null);
        $this->assertIsArray($value);
        $this->assertCount(2, $value);

        // Every element is reduced, not only the one that happens to be first.
        $first  = $value[0];
        $second = $value[1];
        $this->assertInstanceOf(DateTimeImmutable::class, $first);
        $this->assertInstanceOf(DateTimeImmutable::class, $second);
        $this->assertSame('2026-03-01', $first->format('Y-m-d'));
        $this->assertSame('2026-04-01', $second->format('Y-m-d'));
    }

    /**
     * @return iterable<string, array{Closure(DateTime): FieldRule<covariant mixed>, Closure(array<array-key, mixed>): mixed}>
     */
    public static function containersDefaultingToADate(): iterable
    {
        yield 'a shape' => [
            static fn (DateTime $d): FieldRule => Rule::shape(['t' => Rule::dateTime()])->default(['t' => $d]),
            static fn (array $v): mixed => $v['t'],
        ];
        yield 'a list' => [
            static fn (DateTime $d): FieldRule => Rule::list(Rule::dateTime())->maxCount(100)->default([$d]),
            static fn (array $v): mixed => $v[0],
        ];
        yield 'a list of shapes' => [
            static fn (DateTime $d): FieldRule => Rule::list(Rule::shape(['t' => Rule::dateTime()]))->maxCount(100)->default([['t' => $d]]),
            static fn (array $v): mixed => \is_array($v[0]) ? $v[0]['t'] : null,
        ];
        // A list at the top of a default is prepared by default() itself; only a
        // list a container holds is reached through prepareDefault().
        yield 'a shape holding a list' => [
            static fn (DateTime $d): FieldRule => Rule::shape(['t' => Rule::list(Rule::dateTime())->maxCount(100)])->default(['t' => [$d]]),
            static fn (array $v): mixed => \is_array($v['t']) ? $v['t'][0] : null,
        ];
    }

    /**
     * @param Closure(DateTime): FieldRule<covariant mixed> $declare
     * @param Closure(array<array-key, mixed>): mixed       $read
     */
    #[DataProvider('containersDefaultingToADate')]
    public function testADefaultNamingAMutableDateDoesNotHandThatDateOut(Closure $declare, Closure $read): void
    {
        $mutable = new DateTime('2026-01-02T03:04:05+09:00');
        $rule    = $declare($mutable);

        $declared = self::valueOf($rule, null);
        $this->assertIsArray($declared);
        $first = $read($declared);
        $this->assertInstanceOf(DateTimeImmutable::class, $first);
        $this->assertNotSame($mutable, $first);

        // The caller would otherwise be handed the very object the default
        // named, and moving it would move the default of every later input.
        $mutable->modify('+10 years');
        $later = self::valueOf($rule, null);
        $this->assertIsArray($later);
        $second = $read($later);
        $this->assertInstanceOf(DateTimeImmutable::class, $second);
        $this->assertSame($first->format('Y-m-d'), $second->format('Y-m-d'));
    }

    public function testADefaultNamingADateItsKeyCannotReadIsRefusedTheWayTheKeyRefusesIt(): void
    {
        // A day number cannot hold 31 December of a leap year: it reads back
        // into the year after the epoch.
        $held    = new DateTimeImmutable('2024-12-31');
        $message = 'date() reads dates with \'z\', which does not read back the local date 2024-12-31.';

        $this->assertSame('The default of shape() cannot hold its value for "d": ' . $message, $this->assertThrows(
            InvalidArgumentException::class,
            static fn (): mixed => Rule::shape(['d' => Rule::date('z')])->default(['d' => $held]),
        )->getMessage());

        $this->assertSame($message, $this->assertThrows(
            InvalidArgumentException::class,
            static fn (): mixed => Rule::date('z')->default($held),
        )->getMessage());
    }

    public function testADefaultNamingACaseOfAnotherEnumIsRefused(): void
    {
        $this->assertSame(
            'The default of shape() cannot hold its value for "s": default() needs a case of ' . Payment::class . ', got ' . Priority::class . '.',
            $this->assertThrows(
                InvalidArgumentException::class,
                static fn (): mixed => Rule::shape(['s' => Rule::enum(Payment::class)])->default(['s' => Priority::High]),
            )->getMessage(),
        );
    }

    /**
     * @return iterable<string, array{FieldRule<covariant mixed>, mixed, string}>
     */
    public static function elementsOfAnotherType(): iterable
    {
        yield 'int' => [Rule::int(), '3', 'default() needs an int, got string.'];
        yield 'float' => [Rule::float(), '1.5', 'default() needs a float or an int, got string.'];
        yield 'bool' => [Rule::bool(), 0, 'default() needs a bool, got int.'];
        yield 'string' => [Rule::string(), 3, 'default() needs a string, got int.'];
        yield 'decimal' => [Rule::decimal(10, 2), 1.5, 'default() needs an int or a decimal string, got float.'];
        yield 'enum' => [Rule::enum(Payment::class), 'card', 'default() needs a case of ' . Payment::class . ', got string.'];
        yield 'date' => [Rule::date(), '2026-01-02', 'default() needs a DateTimeInterface, got string.'];
        yield 'dateTime' => [Rule::dateTime(), '2026-01-02T00:00:00Z', 'default() needs a DateTimeInterface, got string.'];
        yield 'time' => [Rule::time(), '12:00', 'default() needs a ' . TimeOfDay::class . ', got string.'];
        yield 'array' => [Rule::array(), 'a', 'default() needs an array, got string.'];
        yield 'list' => [Rule::list(Rule::int()), 'a', 'default() needs an array, got string.'];
        yield 'shape' => [Rule::shape(['a' => Rule::int()]), 'a', 'default() needs an array, got string.'];
        yield 'file' => [Rule::file(), 'a', 'file() has no default.'];
    }

    /**
     * @param FieldRule<covariant mixed> $element
     */
    #[DataProvider('elementsOfAnotherType')]
    public function testADefaultNamingSomethingTheElementCannotHoldIsRefused(FieldRule $element, mixed $value, string $message): void
    {
        $this->assertSame('The default of list() cannot hold its element at position 1: ' . $message, $this->assertThrows(
            InvalidArgumentException::class,
            static fn (): mixed => Rule::list($element)->default([null, $value]),
        )->getMessage());
        $this->assertSame('The default of shape() cannot hold its value for "k": ' . $message, $this->assertThrows(
            InvalidArgumentException::class,
            static fn (): mixed => Rule::shape(['k' => $element])->default(['k' => $value]),
        )->getMessage());
    }

    public function testADefaultNamingSomethingOfAnotherTypeInsideANestedContainerIsRefused(): void
    {
        $this->assertSame(
            'The default of list() cannot hold its element at position 0: The default of shape() cannot hold its value for "n": default() needs an int, got string.',
            $this->assertThrows(
                InvalidArgumentException::class,
                static fn (): mixed => Rule::list(Rule::shape(['n' => Rule::int()]))->default([['n' => '3']]),
            )->getMessage(),
        );
        $this->assertSame(
            'The default of shape() cannot hold its value for "l": The default of list() cannot hold its element at position 0: default() needs an int, got string.',
            $this->assertThrows(
                InvalidArgumentException::class,
                static fn (): mixed => Rule::shape(['l' => Rule::list(Rule::int())])->default(['l' => ['3']]),
            )->getMessage(),
        );
    }

    public function testADefaultNamingADecimalItsElementCannotHoldIsRefusedTheWayTheElementRefusesIt(): void
    {
        $message = 'The default of decimal(3, 2) must be a decimal that fits it, got 999.99.';

        $this->assertSame('The default of list() cannot hold its element at position 0: ' . $message, $this->assertThrows(
            InvalidArgumentException::class,
            static fn (): mixed => Rule::list(Rule::decimal(3, 2))->default(['999.99']),
        )->getMessage());
        $this->assertSame($message, $this->assertThrows(
            InvalidArgumentException::class,
            static fn (): mixed => Rule::decimal(3, 2)->default('999.99'),
        )->getMessage());
    }

    public function testAFloatElementOfADefaultTakesAnInt(): void
    {
        $this->assertSame([1.0], self::valueOf(Rule::list(Rule::float())->maxCount(100)->default([1]), null));
    }

    /**
     * @return iterable<string, array{FieldRule<covariant mixed>, mixed, mixed}>
     */
    public static function elementsGivenByDefaultAndByInput(): iterable
    {
        yield 'decimal' => [Rule::decimal(10, 2), '1.5', '1.5'];
        yield 'decimal as a number' => [Rule::decimal(10, 2)->asNumber(), '1.5', '1.5'];
        yield 'decimal from an int' => [Rule::decimal(10, 2), 2, '2'];
        yield 'date' => [Rule::date(), new DateTimeImmutable('2026-01-02'), '2026-01-02'];
        yield 'dateTime' => [Rule::dateTime(), new DateTimeImmutable('2026-01-02T03:04:05+09:00'), '2026-01-02T03:04:05+09:00'];
        yield 'time' => [Rule::time(), TimeOfDay::of(12, 30), '12:30'];
        yield 'enum' => [Rule::enum(Payment::class), Payment::Card, 'card'];
    }

    /**
     * @param FieldRule<covariant mixed> $element
     */
    #[DataProvider('elementsGivenByDefaultAndByInput')]
    public function testAnElementOfADefaultReachesTheCallerAsTheSameInputWould(FieldRule $element, mixed $default, mixed $input): void
    {
        $this->assertSameValue(
            self::valueOf(Rule::list($element)->maxCount(100), [$input]),
            self::valueOf(Rule::list($element)->maxCount(100)->default([$default]), null),
        );
        $this->assertSameValue(
            self::valueOf(Rule::shape(['k' => $element]), ['k' => $input]),
            self::valueOf(Rule::shape(['k' => $element])->default(['k' => $default]), null),
        );
        $this->assertSameValue(
            self::valueOf(Rule::list(Rule::shape(['k' => $element]))->maxCount(100), [['k' => $input]]),
            self::valueOf(Rule::list(Rule::shape(['k' => $element]))->maxCount(100)->default([['k' => $default]]), null),
        );
    }

    /**
     * @param FieldRule<covariant mixed> $element
     */
    #[DataProvider('elementsGivenByDefaultAndByInput')]
    public function testAContainerDefaultComparesEqualToTheSameInput(FieldRule $element, mixed $default, mixed $input): void
    {
        $lists  = [
            'a' => Rule::list($element)->maxCount(100)->default([$default]),
            'b' => Rule::list($element)->maxCount(100)->same('a'),
        ];
        $shapes = [
            'a' => Rule::shape(['k' => $element])->default(['k' => $default]),
            'b' => Rule::shape(['k' => $element])->same('a'),
        ];

        $this->assertFalse(new Validator($lists)->validate(['b' => [$input]])->failed());
        $this->assertFalse(new Validator($shapes)->validate(['b' => ['k' => $input]])->failed());
    }

    public function testAnEmptyElementAndAWrittenOneOfADefaultHaveTheSameType(): void
    {
        $value = self::valueOf(Rule::list(Rule::decimal(10, 2)->asNumber()->default('0'))->maxCount(100)->default(['1.5', null]), null);

        $this->assertSameValue([new Number('1.50'), new Number('0.00')], $value);
    }

    public function testTheDefaultIsBuiltOnceForEveryEmptyElementOfOneValidation(): void
    {
        // Building it for every empty element made an input of many nulls
        // cost the size of the default each time. The next validation builds
        // its own, so that no object is shared between two validations.
        $rule = Rule::list(Rule::list(Rule::decimal(10, 2)->asNumber())->maxCount(100)->default(['1.5']))->maxCount(100);

        $first  = self::valueOf($rule, [null, null]);
        $second = self::valueOf($rule, [null]);
        $this->assertIsArray($first);
        $this->assertIsArray($second);
        $this->assertIsArray($first[0]);
        $this->assertIsArray($first[1]);
        $this->assertIsArray($second[0]);
        $this->assertSame($first[0][0], $first[1][0]);
        $this->assertNotSame($first[0][0], $second[0][0]);
    }

    public function testACopyMadeAfterTheDefaultWasHandedOutBuildsItAgain(): void
    {
        $decimal = Rule::decimal(10, 2)->default('1');
        $this->assertSame('1.00', self::valueOf($decimal, null));
        $this->assertInstanceOf(Number::class, self::valueOf($decimal->asNumber(), null));
    }

    public function testTheComparisonsBetweenTheKeysOfAShapeDoNotRunOnItsDefault(): void
    {
        // A default goes through no rule, and a comparison between two keys
        // is a rule of the shape's keys.
        $rule = Rule::shape([
            'from' => Rule::date(),
            'to'   => Rule::date()->afterField('from'),
        ])->default(['from' => new DateTimeImmutable('2026-02-01'), 'to' => new DateTimeImmutable('2026-01-01')]);

        $value = self::valueOf($rule, null);
        $this->assertIsArray($value);
        $this->assertArrayHasKey('to', $value);
    }

    // ---------------------------------------------------------------
    // ArraySanitize
    // ---------------------------------------------------------------

    public function testRemoveEmptyDropsNullAndTheEmptyStringAndRenumbersAList(): void
    {
        $this->assertSame(['a', 'b'], self::valueOf(Rule::array(ArraySanitize::RemoveEmpty), ['a', null, '', 'b']));
    }

    public function testRemoveEmptyKeepsTheValuesThatOnlyLookEmpty(): void
    {
        $this->assertSame([0, '0', false, []], self::valueOf(Rule::array(ArraySanitize::RemoveEmpty), [0, '0', false, []]));
    }

    public function testRemoveEmptyKeepsTheKeysOfAMap(): void
    {
        $this->assertSame(['b' => 2], self::valueOf(Rule::array(ArraySanitize::RemoveEmpty), ['a' => null, 'b' => 2]));
    }

    public function testUniqueKeepsTheFirstOfEachValueAndRenumbersAList(): void
    {
        $this->assertSame(['a', 'b', 'c'], self::valueOf(Rule::array(ArraySanitize::Unique), ['a', 'b', 'a', 'c', 'b']));
    }

    public function testUniqueComparesTheInputWithStrictEquality(): void
    {
        $this->assertSame(['1', 1, 1.0, true, null, ''], self::valueOf(Rule::array(ArraySanitize::Unique), ['1', 1, 1.0, true, null, '', null]));
        $this->assertSame([[1], ['1']], self::valueOf(Rule::array(ArraySanitize::Unique), [[1], ['1'], [1]]));
    }

    public function testUniqueKeepsTheKeysOfAMap(): void
    {
        $this->assertSame(['a' => 1, 'c' => 2], self::valueOf(Rule::array(ArraySanitize::Unique), ['a' => 1, 'b' => 1, 'c' => 2]));
    }

    public function testUniqueRunsBeforeTheElementsAreGivenTheirType(): void
    {
        $this->assertSame([1, 1], self::valueOf(Rule::list(Rule::int(), ArraySanitize::Unique)->maxCount(100), ['1', 1]));
    }

    public function testAClosureCanSanitizeTheArray(): void
    {
        $rule = Rule::array(static fn (array $value): array => array_reverse($value));

        $this->assertSame(['b', 'a'], self::valueOf($rule, ['a', 'b']));
    }

    public function testASanitizerClosureThatDoesNotReturnAnArrayIsRefused(): void
    {
        // @phpstan-ignore argument.type (the point of the test is that the type refuses it)
        $rule = Rule::array(static fn (array $value): mixed => 'not an array');

        $this->assertSame(
            'An array sanitizer closure must return an array, got string.',
            $this->assertThrows(
                UnexpectedValueException::class,
                static fn (): mixed => new Validator(['v' => $rule])->validate(['v' => ['a']]),
            )->getMessage(),
        );
    }

    public function testSanitizersRunInTheDeclaredOrder(): void
    {
        $rule = Rule::array(
            static fn (array $value): array => [...$value, ''],
            ArraySanitize::RemoveEmpty,
        );

        $this->assertSame(['a'], self::valueOf($rule, ['a']));
    }

    public function testASanitizerDeclaredAfterACaseStillRuns(): void
    {
        $rule = Rule::array(
            ArraySanitize::RemoveEmpty,
            static fn (array $value): array => [...$value, 'added'],
        );

        $this->assertSame(['a', 'added'], self::valueOf($rule, ['a', null]));
    }

    public function testSanitizersDoNotRunOnAValueThatIsNotAnArray(): void
    {
        $this->assertSame(['array'], self::failedRules(Rule::array(ArraySanitize::RemoveEmpty), 'no'));
    }

    public function testAnArrayFieldInsideTheDefaultOfAShapeKeepsItsArray(): void
    {
        $rule = Rule::shape(['tags' => Rule::array()])->default(['tags' => ['a', 'b']]);

        $this->assertSame(['tags' => ['a', 'b']], self::valueOf($rule, null));
    }

    public function testACountRuleRefusesAMalformedMessage(): void
    {
        $e = $this->assertThrows(
            InvalidArgumentException::class,
            static fn (): mixed => Rule::array()->minCount(1, '{label'),
        );

        $this->assertSame('Validation message "{label" is not a valid ICU message pattern.', $e->getMessage());
    }
}
