<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Validation;

use MessageFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sloop\Validation\MessagePlaceholders;

final class MessagePlaceholdersTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function patterns(): iterable
    {
        yield 'no placeholder' => ['Required.', []];
        yield 'plain' => ['{label} and {min}', ['label', 'min']];
        yield 'used twice' => ['{min} {label} {min}', ['min', 'label']];
        yield 'number as a name' => ['{0}', ['0']];
        yield 'name outside ASCII' => ['{ラベル}を{min}', ['ラベル', 'min']];
        yield 'spaces around the name' => ["{ \t\nlabel }", ['label']];
        yield 'white space outside ASCII around the name' => ["{\u{85}\u{200E}\u{200F}label\u{2028}\u{2029}}", ['label']];
        yield 'spaces around the type' => ['{n , plural , other {{min}}}', ['n', 'min']];
        yield 'with a format' => ['{min, number, ::group-off} {max}', ['min', 'max']];
        yield 'braces in a format' => ['{d, date, yyyy {x} {y {z}}} {max}', ['d', 'max']];
        yield 'quoted brace in a format' => ["{d, date, yyyy '}' '{'} {max}", ['d', 'max']];
        yield 'apostrophe pair in a format' => ["{d, date, h 'o''clock'} {max}", ['d', 'max']];
        yield 'select branches' => ['{unit, select, bytes {バイト{a}} other {文字{b}}}{c}', ['unit', 'a', 'b', 'c']];
        yield 'plural branches' => ['{n, plural, offset:1 =1 {one {a}} other {# {b}}}{c}', ['n', 'a', 'b', 'c']];
        yield 'selectordinal branches' => ['{n, selectordinal, one {#st {a}} other {#th {b}}}{c}', ['n', 'a', 'b', 'c']];
        yield 'choice branches' => ['{n, choice, 0#none {a}|1#one {b}}{c}', ['n', 'a', 'b', 'c']];
        yield 'type in uppercase' => ['{unit, SELECT, other {text {a}}}{c}', ['unit', 'a', 'c']];
        yield 'nested branches' => ['{unit, select, other {{n, plural, =1 {1 byte} other {{n, number} bytes {a}}}}}{c}', ['unit', 'n', 'a', 'c']];
        yield 'branch text that looks like a name' => ['{unit, select, bytes {bytes} other {characters}}', ['unit']];
        yield 'apostrophe in a word' => ["can't {label}", ['label']];
        yield 'apostrophe at the end' => ["{label}'", ['label']];
        yield 'apostrophe pair before a placeholder' => ["''{label}", ['label']];
        yield 'quoted closing brace' => ["'}{x}' {label}", ['label']];
        yield 'apostrophe pair inside a quote' => ["'}it''s {x}' {label}", ['label']];
        yield 'quote left open' => ["{label} '}{x}", ['label']];
        yield 'number sign quoted in a plural branch' => ["{n, plural, other {'#{x}' {a}}}", ['n', 'a']];
        yield 'number sign not quoted outside a plural branch' => ["'#{a}'", ['a']];
        yield 'number sign not quoted in a select branch of a plural' => ["{n, plural, other {{g, select, other {'#{a} '#}}}}", ['n', 'g', 'a']];
        yield 'bar quoted in a choice branch' => ["{n, choice, 0#'|{x}' {a}}", ['n', 'a']];
        yield 'bar not quoted outside a choice branch' => ["'|{a}'", ['a']];
        yield 'closing brace that closes nothing' => ['} {label} } {min}', ['label', 'min']];
    }

    /**
     * @param list<string> $names
     */
    #[DataProvider('patterns')]
    public function testReadsTheNamesOfAPatternIcuAccepts(string $pattern, array $names): void
    {
        $this->assertInstanceOf(MessageFormatter::class, MessageFormatter::create('en', $pattern));
        $this->assertSame($names, MessagePlaceholders::names($pattern));
    }

    public function testReadsAQuoteLongerThanTheBacktrackLimit(): void
    {
        $quoted = str_repeat("x''", 1_000_000);

        $this->assertSame(['label'], MessagePlaceholders::names("'}" . $quoted . "' {label}"));
    }
}
