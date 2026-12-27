<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Debug;

use ArrayObject;
use DateTimeImmutable;
use DOMDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveArrayIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use Sloop\Debug\Dumper;
use Sloop\Debug\Format;
use Sloop\Debug\TreeBuilder;
use stdClass;
use WeakMap;
use WeakReference;

final class DumperTest extends TestCase
{
    private const string PLACE = '/app/x.php:7';

    private function text(mixed ...$values): string
    {
        return Dumper::format($values, Format::Text, self::PLACE);
    }

    private function decoded(mixed ...$values): mixed
    {
        return json_decode(Dumper::format($values, Format::Json, self::PLACE), true, 512, \JSON_THROW_ON_ERROR);
    }

    private function firstDecoded(mixed $value): mixed
    {
        $decoded = $this->decoded($value);

        return \is_array($decoded) && \is_array($decoded['values']) ? $decoded['values'][0] : null;
    }

    #[DataProvider('scalarProvider')]
    public function testScalarsAreWrittenInTextAndJson(mixed $value, string $text, mixed $json): void
    {
        $this->assertSame(self::PLACE . "\n" . $text . "\n", $this->text($value));
        $this->assertSame(['dump' => self::PLACE, 'values' => [$json]], $this->decoded($value));
    }

    /**
     * @return array<string, array{mixed, string, mixed}>
     */
    public static function scalarProvider(): array
    {
        return [
            'null'                    => [null, 'null', null],
            'true'                    => [true, 'true', true],
            'false'                   => [false, 'false', false],
            'integer'                 => [-12, '-12', -12],
            'whole float'             => [1.0, '1.0', 1.0],
            'float'                   => [0.1, '0.1', 0.1],
            'not a number'            => [\NAN, 'NAN', ['@float' => 'NAN']],
            'negative infinity'       => [-\INF, '-INF', ['@float' => '-INF']],
            'string with byte length' => ['あ', '"あ" (3)', 'あ'],
            'line feed'               => ["a\nb", '"a\nb" (3)', "a\nb"],
            'backslash and n'         => ['a\nb', '"a\nb" (4)', 'a\nb'],
            'tab'                     => ["a\tb", '"a\tb" (3)', "a\tb"],
            'empty array'             => [[], '[]', []],
            'enum case'               => [Format::Json, Format::class . '::Json', ['@enum' => Format::class . '::Json']],
        ];
    }

    public function testArraysShowTheirSizeAndKeys(): void
    {
        $value = [1, 'k' => [true], "a\nb" => null];

        $this->assertSame(
            self::PLACE . "\n" . 'array(3) [' . "\n"
            . '  0 => 1' . "\n"
            . '  "k" => array(1) [' . "\n"
            . '    0 => true' . "\n"
            . '  ]' . "\n"
            . '  "a\nb" => null' . "\n"
            . ']' . "\n",
            $this->text($value),
        );
        $this->assertSame(['dump' => self::PLACE, 'values' => [$value]], $this->decoded($value));
    }

    public function testObjectsShowEveryPropertyWithItsVisibility(): void
    {
        $value = new ChildSubject();
        $id    = spl_object_id($value);

        $this->assertSame(
            self::PLACE . "\n" . ChildSubject::class . ' #' . $id . ' {' . "\n"
            . '  open => 1' . "\n"
            . '  shared:protected => 2' . "\n"
            . '  secret:' . ParentSubject::class . ':private => 3' . "\n"
            . '  secret:' . ChildSubject::class . ':private => 4' . "\n"
            . '}' . "\n",
            $this->text($value),
        );
        $this->assertSame(
            [
                '@class'                                     => ChildSubject::class,
                '@id'                                        => $id,
                'open'                                       => 1,
                'shared:protected'                           => 2,
                'secret:' . ParentSubject::class . ':private' => 3,
                'secret:' . ChildSubject::class . ':private'  => 4,
            ],
            $this->firstDecoded($value),
        );
    }

    public function testNamedArgumentsAreShownUnderTheirNames(): void
    {
        $this->assertSame(self::PLACE . "\n1\nuser: 2\n", $this->text(1, user: 2));
        $this->assertSame(['dump' => self::PLACE, 'values' => ['0' => 1, 'user' => 2]], $this->decoded(1, user: 2));
    }

    public function testWithoutValuesOnlyThePlaceIsShown(): void
    {
        $this->assertSame(self::PLACE . "\n", $this->text());
        $this->assertSame(['dump' => self::PLACE, 'values' => []], $this->decoded());
    }

    public function testAnObjectIsShownOnceEvenWhenItHoldsItself(): void
    {
        $value       = new stdClass();
        $value->self = $value;
        $id          = spl_object_id($value);

        $this->assertSame(
            self::PLACE . "\nstdClass #" . $id . " {\n  self => stdClass #" . $id . " (shown elsewhere)\n}\n",
            $this->text($value),
        );
        $this->assertSame(
            ['@class' => 'stdClass', '@id' => $id, 'self' => ['@class' => 'stdClass', '@id' => $id, '@seen' => true]],
            $this->firstDecoded($value),
        );
    }

    public function testAnObjectWithoutPropertiesHasEmptyBraces(): void
    {
        $value = new stdClass();

        $this->assertSame(self::PLACE . "\nstdClass #" . spl_object_id($value) . " {}\n", $this->text($value));
        $this->assertSame(['@class' => 'stdClass', '@id' => spl_object_id($value)], $this->firstDecoded($value));
    }

    public function testDebugInfoDecidesWhatIsShown(): void
    {
        $value = new HidingSubject();

        $this->assertSame(
            self::PLACE . "\n" . HidingSubject::class . ' #' . spl_object_id($value) . " {\n  shown => 1\n}\n",
            $this->text($value),
        );
    }

    public function testDebugInfoOfAnInternalClassKeepsTheVisibility(): void
    {
        $value = new ArrayObject([5]);

        $this->assertStringContainsString("\n  storage:ArrayObject:private => array(1) [\n    0 => 5\n  ]\n}\n", $this->text($value));
    }

    public function testDebugInfoReturningNullShowsNothing(): void
    {
        $value = new OptionalInfoSubject(null);

        $this->assertStringEndsWith(" {}\n", $this->text($value));
    }

    public function testPropertyHooksDoNotRun(): void
    {
        $value = new HookedSubject();

        $this->assertStringContainsString("\n  stored => 1\n", $this->text($value));
        $this->assertSame(0, $value->reads);
    }

    public function testALazyObjectStaysUninitialized(): void
    {
        $reflection = new ReflectionClass(HidingSubject::class);
        $value      = $reflection->newLazyGhost(static function (): void {
        });

        $this->assertStringEndsWith(" {}\n", $this->text($value));
        $this->assertTrue($reflection->isUninitializedLazyObject($value));

        $reflection->initializeLazyObject($value);
        $this->assertStringEndsWith(" {\n  shown => 1\n}\n", $this->text($value));
    }

    public function testALazyObjectShowsTheValuesSetSoFarUnlessItsClassHidesThem(): void
    {
        $plain = new ReflectionClass(ParentSubject::class);
        $value = $plain->newLazyGhost(static function (): void {
        });
        $plain->getProperty('secret')->setRawValueWithoutLazyInitialization($value, 7);
        $this->assertStringContainsString(':private => 7', $this->text($value));
        $this->assertTrue($plain->isUninitializedLazyObject($value));

        $hiding = new ReflectionClass(HidingSubject::class);
        $value  = $hiding->newLazyGhost(static function (): void {
        });
        $hiding->getProperty('password')->setRawValueWithoutLazyInitialization($value, 7);
        $this->assertStringEndsWith(" {}\n", $this->text($value));
    }

    public function testTypedPropertiesWithoutAValueAreShown(): void
    {
        $value = new UnfilledSubject();

        $this->assertSame(
            self::PLACE . "\n" . UnfilledSubject::class . ' #' . spl_object_id($value) . " {\n"
                . "  filled => 1\n"
                . '  secret:' . UnfilledSubject::class . ":private => uninitialized(array)\n"
                . "  open => uninitialized(int)\n"
                . "  shared:protected => uninitialized(string)\n"
                . '  secret:' . UnfilledParent::class . ":private => uninitialized(int)\n"
                . "}\n",
            $this->text($value),
        );
        $json = $this->firstDecoded($value);
        $this->assertIsArray($json);
        $this->assertSame(['@uninitialized' => 'int'], $json['open']);
    }

    public function testPropertiesThatNeverHoldAValueAreLeftOut(): void
    {
        $this->assertStringEndsWith(" {}\n", $this->text(new DOMDocument()));
    }

    public function testWeakReferencesAndMapsShowWhatTheyHold(): void
    {
        $key       = new stdClass();
        $id        = spl_object_id($key);
        $map       = new WeakMap();
        $map[$key] = 5;
        $map[$map] = 6;

        $this->assertStringEndsWith(" {\n  object => stdClass #" . $id . " {}\n}\n", $this->text(WeakReference::create($key)));
        $this->assertStringEndsWith(
            " {\n  0 => array(2) [\n    \"key\" => stdClass #" . $id . " {}\n    \"value\" => 5\n  ]\n"
                . "  1 => array(2) [\n    \"key\" => WeakMap #" . spl_object_id($map) . " (shown elsewhere)\n    \"value\" => 6\n  ]\n}\n",
            $this->text($map),
        );
    }

    public function testAnObjectOfAMissingClassIsShown(): void
    {
        $value = unserialize('O:7:"Missing":1:{s:1:"a";i:1;}');

        $this->assertStringEndsWith(" {\n  __PHP_Incomplete_Class_Name => \"Missing\" (7)\n  a => 1\n}\n", $this->text($value));
    }

    public function testAnonymousClassesAreShownWithoutTheirPath(): void
    {
        $value = new class () {
            private int $inner = 1;

            public function inner(): int
            {
                return $this->inner;
            }
        };

        $this->assertSame(1, $value->inner());
        $this->assertSame(
            self::PLACE . "\nclass@anonymous #" . spl_object_id($value) . " {\n  inner:class@anonymous:private => 1\n}\n",
            $this->text($value),
        );
    }

    public function testClosuresShowWhereTheyComeFrom(): void
    {
        $line = __LINE__ + 1;
        $this->assertStringEndsWith(" {\n  file => \"" . __FILE__ . ':' . $line . '" (' . \strlen(__FILE__ . ':' . $line) . ")\n}\n", $this->text(static fn (): int => 1));
        $this->assertStringEndsWith(" {\n  function => \"strlen\" (6)\n}\n", $this->text(strlen(...)));
    }

    public function testResourcesShowTheirTypeOpenAndClosed(): void
    {
        $stream = fopen('php://memory', 'rb');
        if ($stream === false) {
            self::fail('Could not open a memory stream');
        }

        $this->assertSame(self::PLACE . "\nresource(stream)\n", $this->text($stream));
        fclose($stream);
        $this->assertSame(self::PLACE . "\nresource(closed)\n", $this->text($stream));
        $this->assertSame(['@resource' => 'closed'], $this->firstDecoded($stream));
    }

    public function testDatesShowTheirTime(): void
    {
        $this->assertStringContainsString('  date => "2026-01-02 03:04:05.000000" (26)', $this->text(new DateTimeImmutable('2026-01-02 03:04:05 UTC')));
    }

    public function testEntriesOverTheLimitAreCutAndCounted(): void
    {
        $value = range(1, TreeBuilder::MAX_ENTRIES + 3);

        $text = $this->text($value);
        $this->assertStringContainsString("\n  2499 => 2500\n  ... 3 more\n]\n", $text);
        $this->assertStringNotContainsString('2500 =>', $text);

        $json = $this->firstDecoded($value);
        $this->assertIsArray($json);
        $this->assertTrue(array_is_list($json));
        $this->assertCount(TreeBuilder::MAX_ENTRIES + 1, $json);
        $this->assertSame(['@cut' => 3], $json[TreeBuilder::MAX_ENTRIES]);
    }

    public function testTheLimitCountsTheEntriesOfAllTheValues(): void
    {
        $text = $this->text(range(1, 1500), range(1, 1500), [1]);

        $this->assertStringContainsString("\n  999 => 1000\n  ... 500 more\n]\narray(1) [\n  ... 1 more\n]\n", $text);
    }

    public function testAnObjectShownOnTheLastLevelIsReferredToLater(): void
    {
        $object        = new stdClass();
        $object->value = 1;
        $deep          = [$object, $object];
        for ($level = 2; $level < TreeBuilder::MAX_DEPTH; $level++) {
            $deep = [$deep];
        }
        $text = $this->text($deep);

        $this->assertSame(1, substr_count($text, 'value => 1'));
        $this->assertSame(1, substr_count($text, 'shown elsewhere'));
    }

    public function testExactlyTheLimitIsNotCut(): void
    {
        $this->assertStringNotContainsString('more', $this->text(range(1, TreeBuilder::MAX_ENTRIES)));
    }

    public function testALargeValueDoesNotTakeThePlaceOfItsSiblings(): void
    {
        $this->assertStringContainsString("\n  \"after\" => 1\n", $this->text(['large' => range(1, TreeBuilder::MAX_ENTRIES), 'after' => 1]));
    }

    public function testTheCutOfAnArrayWithKeysIsAMember(): void
    {
        $json = $this->firstDecoded(array_fill_keys(array_map(static fn (int $n): string => 'k' . $n, range(1, TreeBuilder::MAX_ENTRIES + 1)), 0));

        $this->assertIsArray($json);
        $this->assertSame(1, $json['@cut']);
        $this->assertSame(0, $json['k1']);
    }

    public function testAnArrayCutToNothingOrToItsFirstKeysStaysAnObject(): void
    {
        $full = range(1, TreeBuilder::MAX_ENTRIES);

        $json = $this->decoded($full, ['k' => 1], [1]);
        $this->assertIsArray($json);
        $this->assertIsArray($json['values']);
        $this->assertSame(['@cut' => 1], $json['values'][1]);
        $this->assertSame([['@cut' => 1]], $json['values'][2]);

        $json = $this->firstDecoded([...$full, 'k' => 1]);
        $this->assertIsArray($json);
        $this->assertSame(1, $json['@cut']);
    }

    public function testAnObjectCutToNothingIsNotReferredToLater(): void
    {
        $object = new ParentSubject();
        $text   = $this->text(range(1, TreeBuilder::MAX_ENTRIES), $object, $object);

        $this->assertSame(2, substr_count($text, " {\n  ... 3 more\n}\n"));
        $this->assertStringNotContainsString('shown elsewhere', $text);
    }

    public function testManyLargeObjectsDoNotAddUp(): void
    {
        $values = [];
        for ($n = 0; $n < 500; $n++) {
            $values[] = new LargeSubject();
        }

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $text   = $this->text($values);

        $this->assertSame(500, substr_count($text, ' more'));
        $this->assertLessThan(20_000_000, memory_get_peak_usage() - $before);
    }

    public function testAnIteratorThatForwardsMethodsShowsItsOwnProperties(): void
    {
        $value = new ForwardingSubject(new RecursiveArrayIterator([1]));
        $this->assertStringEndsWith(" {\n  mine => 1\n}\n", $this->text($value));

        $value = new ReflectionClass(ForwardingSubject::class)->newInstanceWithoutConstructor();
        $this->assertStringEndsWith(" {\n  mine => 1\n}\n", $this->text($value));
    }

    public function testLevelsOverTheLimitAreCut(): void
    {
        $value = ['last'];
        for ($level = 1; $level < TreeBuilder::MAX_DEPTH; $level++) {
            $value = [$value];
        }

        $this->assertStringContainsString('"last"', $this->text($value));
        $this->assertStringNotContainsString('more', $this->text($value));
        $this->assertStringContainsString(str_repeat('  ', TreeBuilder::MAX_DEPTH) . "0 => array(1) [\n" . str_repeat('  ', TreeBuilder::MAX_DEPTH + 1) . "... 1 more\n", $this->text([$value]));
    }

    public function testAnObjectCutByDepthIsNotReferredToLater(): void
    {
        $object        = new stdClass();
        $object->value = 1;
        $deep          = [$object];
        for ($level = 1; $level < TreeBuilder::MAX_DEPTH; $level++) {
            $deep = [$deep];
        }

        $this->assertStringNotContainsString('shown elsewhere', $this->text([$deep, $deep]));
    }

    public function testManySightsOfALargeObjectBelowTheLastLevelDoNotAddUp(): void
    {
        $map  = new WeakMap();
        $keys = [];
        for ($n = 0; $n < 500; $n++) {
            $keys[$n]       = new stdClass();
            $map[$keys[$n]] = $n;
        }
        $deep = array_fill(0, 1000, $map);
        for ($level = 1; $level < TreeBuilder::MAX_DEPTH; $level++) {
            $deep = [$deep];
        }

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $text   = $this->text($deep);

        $this->assertSame(1000, substr_count($text, '... 500 more'));
        $this->assertLessThan(20_000_000, memory_get_peak_usage() - $before);
    }

    public function testAnEmptyObjectBelowTheLastLevelHasEmptyBraces(): void
    {
        $object = new stdClass();
        $deep   = $object;
        for ($level = 0; $level < TreeBuilder::MAX_DEPTH; $level++) {
            $deep = [$deep];
        }

        $this->assertStringContainsString('0 => stdClass #' . spl_object_id($object) . " {}\n", $this->text($deep));
    }

    public function testAnObjectBelowTheLastLevelIsReadOnce(): void
    {
        $object = new CountingSubject();
        $deep   = [$object, $object, $object];
        for ($level = 1; $level < TreeBuilder::MAX_DEPTH; $level++) {
            $deep = [$deep];
        }

        $this->assertSame(3, substr_count($this->text($deep), '... 1 more'));
        $this->assertSame(1, $object->reads);
    }

    public function testANameWithALineBreakStaysOnOneLine(): void
    {
        $this->assertSame(self::PLACE . "\na\\nb: 1\n", $this->text(...["a\nb" => 1]));
    }

    public function testACallFromElsewhereHasNoPlace(): void
    {
        ob_start();
        Dumper::write([1]);

        $this->assertSame("unknown\n1\n", ob_get_clean());
    }

    public function testHtmlEscapesEverythingThatComesFromTheValues(): void
    {
        $evil          = new stdClass();
        $evil->{'<k>'} = '<v>';
        $html          = Dumper::format(['<n>' => ['<a>' => $evil]], Format::Html, '/<p>.php:1');

        $this->assertSame([], array_values(array_filter(
            ['<k>', '<v>', '<n>', '<a>', '<p>'],
            static fn (string $tag): bool => str_contains($html, $tag),
        )));
        $this->assertStringContainsString('&lt;k&gt; =&gt; <span style="color:green">&quot;&lt;v&gt;&quot; (3)</span>', $html);
        $this->assertStringStartsWith('<pre><span style="text-decoration:underline">/&lt;p&gt;.php:1</span>' . "\n", $html);
        $this->assertStringEndsWith("</pre>\n", $html);
    }

    public function testHtmlColorsTheTypes(): void
    {
        $html = Dumper::format([1, null, new stdClass()], Format::Html, self::PLACE);

        $this->assertStringContainsString('<span style="color:teal">1</span>', $html);
        $this->assertStringContainsString('<span style="color:darkorange">null</span>', $html);
        $this->assertStringContainsString('<span style="font-weight:bold">stdClass #', $html);
    }

    public function testJsonHasNoTagsAndSurvivesInvalidUtf8(): void
    {
        $json = Dumper::format(["<b>&\xFF/あ", 1.0], Format::Json, self::PLACE);

        $this->assertSame('{"dump":"/app/x.php:7","values":["\u003Cb\u003E\u0026' . "\u{FFFD}" . '/あ",1.0]}' . "\n", $json);
    }
}

class ParentSubject
{
    public int $open = 1;

    protected int $shared = 2;

    private int $secret = 3;

    public function parentSecret(): int
    {
        return $this->secret;
    }
}

final class ChildSubject extends ParentSubject
{
    private int $secret = 4;

    public function secret(): int
    {
        return $this->secret;
    }
}

abstract class UnfilledParent
{
    public static int $static;

    public int $open;

    protected string $shared;

    private int $secret;

    public function fillParent(int $secret): void
    {
        $this->secret = $secret;
    }

    public function parentSecret(): int
    {
        return $this->secret;
    }
}

final class UnfilledSubject extends UnfilledParent
{
    public int $filled = 1;

    /**
     * @var list<int>
     */
    private array $secret;

    /**
     * @param list<int> $secret
     */
    public function fill(array $secret): void
    {
        $this->secret = $secret;
    }

    /**
     * @return list<int>
     */
    public function secret(): array
    {
        return $this->secret;
    }
}

final class HidingSubject
{
    public int $password = 9;

    public int $other = 0;

    /**
     * @return array<string, int>
     */
    public function __debugInfo(): array
    {
        return ['shown' => $this->password - 8];
    }
}

/**
 * @extends RecursiveIteratorIterator<RecursiveArrayIterator<int, int>>
 */
final class ForwardingSubject extends RecursiveIteratorIterator
{
    public int $mine = 1;
}

final class LargeSubject
{
    /**
     * @return list<int>
     */
    public function __debugInfo(): array
    {
        return range(1, 5000);
    }
}

final class CountingSubject
{
    public int $reads = 0;

    /**
     * @return array<string, int>
     */
    public function __debugInfo(): array
    {
        $this->reads++;

        return ['shown' => 1];
    }
}

final class HookedSubject
{
    public int $reads = 0;

    public int $stored = 1 {
        get {
            $this->reads++;

            return $this->stored;
        }
    }
}

final readonly class OptionalInfoSubject
{
    /**
     * @param array<string, int>|null $info
     */
    public function __construct(private ?array $info)
    {
    }

    /**
     * Without a return type: PHP 8.6 deprecates a nullable one here.
     *
     * @return array<string, int>|null
     */
    public function __debugInfo()
    {
        return $this->info;
    }
}
