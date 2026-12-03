<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Validation;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Nyholm\Psr7\Stream;
use Nyholm\Psr7\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sloop\Clock\FrozenClock;
use Sloop\Support\TimeOfDay;
use Sloop\Tests\Support\ThrowsAssertions;
use Sloop\Validation\Chars;
use Sloop\Validation\FieldRule;
use Sloop\Validation\LengthUnit;
use Sloop\Validation\Rule;
use Sloop\Validation\StringRule;
use Sloop\Validation\ValidationError;
use Sloop\Validation\ValidationMessages;
use Sloop\Validation\Validator;

final class MessageParametersTest extends TestCase
{
    use ThrowsAssertions;

    protected function setUp(): void
    {
        ValidationMessages::reset();
    }

    protected function tearDown(): void
    {
        ValidationMessages::reset();
    }

    /**
     * @param FieldRule<covariant mixed, mixed> $rule
     */
    private static function onlyError(FieldRule $rule, mixed $value): ValidationError
    {
        $errors = new Validator(
            ['other' => self::bounded(), 'day' => Rule::date(), 'v' => $rule],
            new FrozenClock(new DateTimeImmutable('2026-01-02T00:00:00Z')),
        )->validate(['other' => 'x', 'day' => '2026-01-02', 'v' => $value])->errors();

        self::assertSame(['v'], array_keys($errors));
        self::assertCount(1, $errors['v']);

        return $errors['v'][0];
    }

    private static function bounded(): StringRule
    {
        return Rule::string()->maxLength(9, unit: LengthUnit::Codepoints);
    }

    /**
     * @return iterable<string, array{string, Closure(): FieldRule<covariant mixed, mixed>, mixed}>
     */
    public static function failures(): iterable
    {
        $day  = new DateTimeImmutable('2026-01-02T00:00:00Z');
        $noon = TimeOfDay::of(12, 0);

        yield 'required' => ['required', static fn (): FieldRule => Rule::string()->required(), null];
        yield 'string' => ['string', static fn (): FieldRule => Rule::string(), []];
        yield 'int' => ['int', static fn (): FieldRule => Rule::int(), 'x'];
        yield 'float' => ['float', static fn (): FieldRule => Rule::float(), 'x'];
        yield 'bool' => ['bool', static fn (): FieldRule => Rule::bool(), 'x'];
        yield 'decimal' => ['decimal', static fn (): FieldRule => Rule::decimal(5, 2), 'x'];
        yield 'enum' => ['enum', static fn (): FieldRule => Rule::enum(LengthUnit::class), 'x'];
        yield 'date' => ['date', static fn (): FieldRule => Rule::date(), 'x'];
        yield 'dateTime' => ['dateTime', static fn (): FieldRule => Rule::dateTime(), 'x'];
        yield 'time' => ['time', static fn (): FieldRule => Rule::time(), 'x'];
        yield 'file' => ['file', Rule::file(...), 'x'];
        yield 'upload' => ['upload', Rule::file(...), new UploadedFile(Stream::create(''), 0, \UPLOAD_ERR_PARTIAL)];
        yield 'array' => ['array', static fn (): FieldRule => Rule::array(), 'x'];
        yield 'minLength' => ['minLength', static fn (): FieldRule => Rule::string()->minLength(2), 'x'];
        yield 'maxLength' => ['maxLength', static fn (): FieldRule => Rule::string()->maxLength(1), 'xx'];
        yield 'exactLength' => ['exactLength', static fn (): FieldRule => Rule::string()->exactLength(2), 'x'];
        yield 'blockSize' => ['blockSize', static fn (): FieldRule => Rule::string()->blockSize(2), 'x'];
        yield 'regex' => ['regex', static fn (): FieldRule => Rule::string()->regex('/y/'), 'x'];
        yield 'in of a string' => ['in', static fn (): FieldRule => Rule::string()->in(['y']), 'x'];
        yield 'in of an int' => ['in', static fn (): FieldRule => Rule::int()->in([1]), 2];
        yield 'in of a float' => ['in', static fn (): FieldRule => Rule::float()->in([1.0]), 2.0];
        yield 'in of an enum' => ['in', static fn (): FieldRule => Rule::enum(LengthUnit::class)->in([LengthUnit::Bytes]), 'graphemes'];
        yield 'notIn of a string' => ['notIn', static fn (): FieldRule => Rule::string()->notIn(['x']), 'x'];
        yield 'notIn of an int' => ['notIn', static fn (): FieldRule => Rule::int()->notIn([1]), 1];
        yield 'notIn of a float' => ['notIn', static fn (): FieldRule => Rule::float()->notIn([1.0]), 1.0];
        yield 'notIn of an enum' => ['notIn', static fn (): FieldRule => Rule::enum(LengthUnit::class)->notIn([LengthUnit::Bytes]), 'bytes'];
        yield 'notContains' => ['notContains', static fn (): FieldRule => Rule::string()->notContains(['x']), 'x'];
        yield 'notContainsField' => ['notContainsField', static fn (): FieldRule => self::bounded()->notContainsField('other'), 'axb'];
        yield 'chars' => ['chars', static fn (): FieldRule => Rule::string()->chars([Chars::Numeric]), 'x'];
        yield 'notChars' => ['notChars', static fn (): FieldRule => Rule::string()->notChars([Chars::Alpha]), 'x'];
        yield 'minCharClasses' => ['minCharClasses', static fn (): FieldRule => Rule::string()->minCharClasses(2, [Chars::Alpha, Chars::Numeric]), 'x'];
        yield 'combiningRun' => ['combiningRun', static fn (): FieldRule => Rule::string()->chars([Chars::Alpha]), 'x' . str_repeat("\u{301}", 31)];
        yield 'email' => ['email', static fn (): FieldRule => Rule::string()->email(), 'x'];
        yield 'url' => ['url', static fn (): FieldRule => Rule::string()->url(), 'x'];
        yield 'ip' => ['ip', static fn (): FieldRule => Rule::string()->ip(), 'x'];
        yield 'min of an int' => ['min', static fn (): FieldRule => Rule::int()->min(2), 1];
        yield 'min of a float' => ['min', static fn (): FieldRule => Rule::float()->min(2.0), 1.0];
        yield 'min of a decimal' => ['min', static fn (): FieldRule => Rule::decimal(5, 2)->min(2), '1'];
        yield 'max of an int' => ['max', static fn (): FieldRule => Rule::int()->max(2), 3];
        yield 'max of a float' => ['max', static fn (): FieldRule => Rule::float()->max(2.0), 3.0];
        yield 'max of a decimal' => ['max', static fn (): FieldRule => Rule::decimal(5, 2)->max(2), '3'];
        yield 'between of an int' => ['between', static fn (): FieldRule => Rule::int()->between(2, 3), 1];
        yield 'between of a float' => ['between', static fn (): FieldRule => Rule::float()->between(2.0, 3.0), 1.0];
        yield 'between of a decimal' => ['between', static fn (): FieldRule => Rule::decimal(5, 2)->between(2, 3), '1'];
        yield 'before a date' => ['before', static fn (): FieldRule => Rule::date()->before($day), '2026-01-02'];
        yield 'before a time' => ['before', static fn (): FieldRule => Rule::time()->before($noon), '12:00'];
        yield 'beforeOrEqual a date' => ['beforeOrEqual', static fn (): FieldRule => Rule::date()->beforeOrEqual($day), '2026-01-03'];
        yield 'beforeOrEqual a time' => ['beforeOrEqual', static fn (): FieldRule => Rule::time()->beforeOrEqual($noon), '13:00'];
        yield 'after a date' => ['after', static fn (): FieldRule => Rule::date()->after($day), '2026-01-02'];
        yield 'after a time' => ['after', static fn (): FieldRule => Rule::time()->after($noon), '12:00'];
        yield 'afterOrEqual a date' => ['afterOrEqual', static fn (): FieldRule => Rule::date()->afterOrEqual($day), '2026-01-01'];
        yield 'afterOrEqual a time' => ['afterOrEqual', static fn (): FieldRule => Rule::time()->afterOrEqual($noon), '11:00'];
        yield 'beforeNow' => ['beforeNow', static fn (): FieldRule => Rule::date()->beforeNow(), '2026-01-02'];
        yield 'beforeOrEqualNow' => ['beforeOrEqualNow', static fn (): FieldRule => Rule::date()->beforeOrEqualNow(), '2026-01-03'];
        yield 'afterNow' => ['afterNow', static fn (): FieldRule => Rule::date()->afterNow(), '2026-01-02'];
        yield 'afterOrEqualNow' => ['afterOrEqualNow', static fn (): FieldRule => Rule::date()->afterOrEqualNow(), '2026-01-01'];
        yield 'beforeField' => ['beforeField', static fn (): FieldRule => Rule::date()->beforeField('day'), '2026-01-02'];
        yield 'beforeOrEqualField' => ['beforeOrEqualField', static fn (): FieldRule => Rule::date()->beforeOrEqualField('day'), '2026-01-03'];
        yield 'afterField' => ['afterField', static fn (): FieldRule => Rule::date()->afterField('day'), '2026-01-02'];
        yield 'afterOrEqualField' => ['afterOrEqualField', static fn (): FieldRule => Rule::date()->afterOrEqualField('day'), '2026-01-01'];
        yield 'maxSize' => ['maxSize', static fn (): FieldRule => Rule::file()->maxSize(1), new UploadedFile(Stream::create('xx'), 2, \UPLOAD_ERR_OK)];
        yield 'mimeTypes' => ['mimeTypes', static fn (): FieldRule => Rule::file()->mimeTypes(['image/png']), new UploadedFile(Stream::create('xx'), 2, \UPLOAD_ERR_OK)];
        yield 'minCount' => ['minCount', static fn (): FieldRule => Rule::array()->minCount(2), ['x']];
        yield 'maxCount' => ['maxCount', static fn (): FieldRule => Rule::array()->maxCount(1), ['x', 'y']];
        yield 'betweenCount' => ['betweenCount', static fn (): FieldRule => Rule::array()->betweenCount(2, 3), ['x']];
        yield 'exactCount' => ['exactCount', static fn (): FieldRule => Rule::array()->exactCount(2), ['x']];
        yield 'distinct' => ['distinct', static fn (): FieldRule => Rule::array()->distinct(), ['x', 'x']];
        yield 'same' => ['same', static fn (): FieldRule => self::bounded()->same('other'), 'y'];
        yield 'different' => ['different', static fn (): FieldRule => self::bounded()->different('other'), 'x'];
        yield 'requiredWith' => ['requiredWith', static fn (): FieldRule => Rule::string()->requiredWith('other'), null];
        yield 'requiredIf' => ['requiredIf', static fn (): FieldRule => Rule::string()->requiredIf('other', 'x'), null];
    }

    /**
     * @param Closure(): FieldRule<covariant mixed, mixed> $declare
     */
    #[DataProvider('failures')]
    public function testMessageCanUseExactlyTheLabelAndTheParametersTheRuleReports(string $rule, Closure $declare, mixed $value): void
    {
        $error = self::onlyError($declare(), $value);
        $this->assertSame($rule, $error->rule);

        $e = $this->assertThrows(InvalidArgumentException::class, static fn () => ValidationMessages::assertRuleMessage($rule, '{nope}'));

        $usable = '{' . implode('}, {', ['label', ...array_keys($error->params)]) . '}';
        $this->assertSame(
            'Validation message "{nope}" has {nope}, which the rule "' . $rule . '" does not fill in. It can use ' . $usable . '.',
            $e->getMessage(),
        );
        ValidationMessages::assertRuleMessage($rule, $usable);
    }

    public function testEveryRuleOfTheLanguageFileIsCovered(): void
    {
        $messages = require \dirname(__DIR__, 3) . '/lang/en/validation.php';
        $this->assertIsArray($messages);

        $covered = [];
        foreach (self::failures() as [$rule]) {
            $covered[$rule] = true;
        }

        $this->assertSame([], array_diff_key($messages, $covered));
    }

    public function testFrameworkMessagesUseOnlyWhatTheirRulesFillIn(): void
    {
        ValidationMessages::load(\dirname(__DIR__, 3) . '/lang');

        $this->assertSame('The {label} field is required.', ValidationMessages::get('required'));
    }

    public function testMisspelledPlaceholderInTheLanguageFileThrowsAndLoadsNothing(): void
    {
        $e = $this->assertThrows(InvalidArgumentException::class, static fn () => ValidationMessages::load(__DIR__ . '/fixtures/misspelled'));

        $this->assertSame(
            'Validation message "{label} is longer than {max, plural, =1 {1 letter} other {{mux} letters}}." has {mux}, '
            . 'which the rule "maxLength" does not fill in. It can use {label}, {max}, {unit}.',
            $e->getMessage(),
        );
        $this->assertSame('The {label} field is required.', ValidationMessages::get('required'));
    }

    /**
     * @return iterable<string, array{Closure(): mixed, string}>
     */
    public static function misspelledDeclarations(): iterable
    {
        yield 'rule on the value' => [static fn () => Rule::string()->minLength(3, message: '{mim}'), '"{mim}" has {mim}, which the rule "minLength" does not fill in. It can use {label}, {min}, {unit}.'];
        yield 'rule with a limit made at validation' => [static fn () => Rule::date()->beforeNow(message: '{max}'), '"{max}" has {max}, which the rule "beforeNow" does not fill in. It can use {label}, {limit}.'];
        yield 'rule on the size' => [static fn () => Rule::array()->maxCount(3, message: '{count}'), '"{count}" has {count}, which the rule "maxCount" does not fill in. It can use {label}, {max}.'];
        yield 'rule on the elements' => [static fn () => Rule::array()->distinct('{value}'), '"{value}" has {value}, which the rule "distinct" does not fill in. It can use {label}.'];
        yield 'required()' => [static fn () => Rule::string()->required('{title}'), '"{title}" has {title}, which the rule "required" does not fill in. It can use {label}.'];
        yield 'condition' => [static fn () => Rule::string()->requiredWith('a', '{value}'), '"{value}" has {value}, which the rule "requiredWith" does not fill in. It can use {label}, {other}.'];
        yield 'comparison' => [static fn () => Rule::string()->same('a', '{field}'), '"{field}" has {field}, which the rule "same" does not fill in. It can use {label}, {other}.'];
        yield 'using()' => [static fn () => Rule::string()->using('even', static fn (string $v): bool => true, '{min}'), '"{min}" has {min}, which the rule "even" does not fill in. It can use {label}.'];
        yield 'two names' => [static fn () => Rule::int()->min(1, '{a} {label} {b}'), '"{a} {label} {b}" has {a}, {b}, which the rule "min" does not fill in. It can use {label}, {min}.'];
        yield 'another case' => [static fn () => Rule::int()->min(1, '{Min}'), '"{Min}" has {Min}, which the rule "min" does not fill in. It can use {label}, {min}.'];
        yield 'message()' => [static fn () => Rule::int()->min(1)->message('{label} >= {min}'), '"{label} >= {min}" has {min}, but message() applies to every rule of the field and can only use {label}. Give a message that uses the parameters of a rule to that rule, with message:.'];
    }

    /**
     * @param Closure(): mixed $declare
     */
    #[DataProvider('misspelledDeclarations')]
    public function testPlaceholderNothingFillsInThrowsAtDeclaration(Closure $declare, string $message): void
    {
        $e = $this->assertThrows(InvalidArgumentException::class, $declare);

        $this->assertSame('Validation message ' . $message, $e->getMessage());
    }
}
