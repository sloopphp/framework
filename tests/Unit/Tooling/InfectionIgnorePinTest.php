<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Tooling;

use ColinODell\Json5\Json5Decoder;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class InfectionIgnorePinTest extends TestCase
{
    private const string CONFIG = __DIR__ . '/../../../infection.json5';

    private const string RECORDED = __DIR__ . '/../../../.claude/infection-pins.json';

    /**
     * Characters fnmatch() treats as wildcards under FNM_NOESCAPE.
     *
     * IgnoreConfig::isIgnored() matches every entry with fnmatch(), so an
     * entry carrying one of these does not name a single line and cannot be
     * checked against one.
     */
    private const string WILDCARDS = '*?[';

    /**
     * Read the mutators section of the Infection config.
     *
     * The file is JSON5, so it is parsed with the same decoder Infection
     * itself uses rather than a hand written scanner over its comments.
     *
     * @return array<array-key, mixed> Settings keyed by mutator, profile or global setting
     */
    private function mutatorSettings(): array
    {
        $contents = file_get_contents(self::CONFIG);
        if ($contents === false) {
            self::fail('Could not read ' . self::CONFIG);
        }

        $config = Json5Decoder::decode($contents, true);
        if (!\is_array($config)) {
            self::fail('infection.json5 did not decode to an object.');
        }

        $mutators = $config['mutators'] ?? null;
        if (!\is_array($mutators)) {
            self::fail('infection.json5 has no mutators section, so no ignore entry could be read.');
        }

        return $mutators;
    }

    /**
     * Collect the ignore entries of a decoded mutators section.
     *
     * Entries live either under a mutator's own "ignore" list or under the
     * "global-ignore" list, which MutatorResolver merges into the ignore list
     * of every mutator. Everything else a mutator can carry (a bare bool, a
     * regex list) holds no entry.
     *
     * @param  array<array-key, mixed> $mutators Decoded mutators section
     * @return list<string>            Entries such as Class::method or Class::method::line
     */
    private function entriesIn(array $mutators): array
    {
        $entries = [];
        foreach ($mutators as $key => $settings) {
            if (!\is_array($settings)) {
                continue;
            }

            $list = $key === 'global-ignore' ? $settings : $settings['ignore'] ?? null;
            if (!\is_array($list)) {
                continue;
            }

            foreach ($list as $entry) {
                if (\is_string($entry)) {
                    $entries[] = $entry;
                }
            }
        }

        return $entries;
    }

    /**
     * Read every ignore entry from the Infection config.
     *
     * @return list<string> Entries such as Class::method or Class::method::line
     */
    private function ignoreEntries(): array
    {
        return $this->entriesIn($this->mutatorSettings());
    }

    /**
     * Report whether an entry names one line that can be checked.
     *
     * @param  string $entry One ignore entry
     * @return bool   True when the entry is a wildcard free Class::method::line
     */
    private function isCheckablePin(string $entry): bool
    {
        return substr_count($entry, '::') === 2
            && strpbrk($entry, self::WILDCARDS) === false;
    }

    /**
     * Collect the ignore entries that name one checkable line.
     *
     * @return list<string> Entries in Class::method::line form
     */
    private function linePins(): array
    {
        return array_values(array_filter($this->ignoreEntries(), $this->isCheckablePin(...)));
    }

    /**
     * Describe why a line pinned ignore entry no longer matches its method.
     *
     * @param  string      $entry An entry that isCheckablePin() accepted
     * @return string|null Reason the pin is stale, or null when it still holds
     */
    private function pinFailure(string $entry): ?string
    {
        [$class, $method, $line] = explode('::', $entry);
        if (preg_match('/\A\d+\z/', $line) !== 1) {
            return $entry . ' ends in ' . $line . ', which is not a line number.';
        }

        if (!method_exists($class, $method)) {
            return $entry . ' names a method that does not exist.';
        }

        $reflection = new ReflectionMethod($class, $method);
        $start      = $reflection->getStartLine();
        $end        = $reflection->getEndLine();
        $pinned     = (int) $line;
        if ($start === false || $end === false) {
            return $entry . ' names a method with no source location, so no line can be checked.';
        }

        if ($pinned < $start || $pinned > $end) {
            return $entry . ' is outside ' . $method . '(), which now spans lines '
                . $start . ' to ' . $end . '.';
        }

        return null;
    }

    /**
     * Read what every line pin was recorded to point at.
     *
     * @return array<string, array{line: string, nth: int}> Recorded line keyed by entry
     */
    private function recordedLines(): array
    {
        $contents = file_get_contents(self::RECORDED);
        if ($contents === false) {
            self::fail('Could not read ' . self::RECORDED);
        }

        $document = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        $pins     = \is_array($document) ? $document['pins'] ?? null : null;
        if (!\is_array($pins)) {
            self::fail('infection-pins.json has no pins object.');
        }

        $recorded = [];
        foreach ($pins as $entry => $line) {
            $recorded[(string) $entry] = $this->recordedLine((string) $entry, $line);
        }

        return $recorded;
    }

    /**
     * Read one record of infection-pins.json.
     *
     * @param  string                        $entry Entry the record belongs to
     * @param  mixed                         $line  Decoded record
     * @return array{line: string, nth: int} The recorded line and its position among lines that read the same
     */
    private function recordedLine(string $entry, mixed $line): array
    {
        $text = \is_array($line) ? $line['line'] ?? null : null;
        $nth  = \is_array($line) ? $line['nth'] ?? null : null;
        if (!\is_string($text) || !\is_int($nth) || $nth < 0) {
            self::fail('infection-pins.json holds a malformed record for ' . $entry . '.');
        }

        return ['line' => $text, 'nth' => $nth];
    }

    /**
     * Find where the recorded line of a pin now sits inside its method.
     *
     * Lines are compared trimmed, so indentation and a carriage return left by
     * a checkout with CRLF endings do not count as a change.
     *
     * @param  list<string> $lines Source lines of the file, line endings stripped
     * @param  int          $start First line of the method
     * @param  int          $end   Last line of the method
     * @param  string       $text  Recorded line, trimmed
     * @param  int          $nth   How many lines with the same text precede it in the method
     * @return int|null     Line number of the recorded line, or null when the method no longer holds it
     */
    private function recordedLineNumber(array $lines, int $start, int $end, string $text, int $nth): ?int
    {
        $seen = 0;
        for ($number = $start; $number <= $end; $number++) {
            if (trim($lines[$number - 1] ?? '') !== $text) {
                continue;
            }

            if ($seen === $nth) {
                return $number;
            }

            $seen++;
        }

        return null;
    }

    /**
     * Describe why a pin no longer points at the line it was recorded against.
     *
     * @param  string                        $entry    An entry that isCheckablePin() accepted
     * @param  array{line: string, nth: int} $recorded What the entry was recorded to point at
     * @param  list<string>                  $lines    Source lines of the file, line endings stripped
     * @param  int                           $start    First line of the method
     * @param  int                           $end      Last line of the method
     * @return string|null                   Reason the pin moved, or null when it still points at the recorded line
     */
    private function contentFailure(string $entry, array $recorded, array $lines, int $start, int $end): ?string
    {
        $pinned = (int) substr($entry, (int) strrpos($entry, '::') + 2);
        $now    = $this->recordedLineNumber($lines, $start, $end, $recorded['line'], $recorded['nth']);
        if ($now === $pinned) {
            return null;
        }

        $occurrence = 'occurrence ' . ($recorded['nth'] + 1) . ' of `' . $recorded['line'] . '`';
        if ($now === null) {
            return $entry . ' was recorded against ' . $occurrence . ', which the method no longer holds. '
                . 'Re-read whether the ignore still holds, then update infection.json5 and infection-pins.json.';
        }

        return $entry . ' was recorded against ' . $occurrence . ', which now sits at line ' . $now
            . '. Move the pin there in infection.json5 and infection-pins.json.';
    }

    /**
     * Compare a pin with what it was recorded to point at, reading its method from the source.
     *
     * @param  string                        $entry    An entry that isCheckablePin() accepted and pinFailure() passed
     * @param  array{line: string, nth: int} $recorded What the entry was recorded to point at
     * @return string|null                   Reason the pin moved, or null when it still points at the recorded line
     */
    private function pinContentFailure(string $entry, array $recorded): ?string
    {
        [$class, $method] = explode('::', $entry);
        if (!method_exists($class, $method)) {
            return $entry . ' names a method that does not exist.';
        }

        $reflection = new ReflectionMethod($class, $method);
        $file       = $reflection->getFileName();
        $start      = $reflection->getStartLine();
        $end        = $reflection->getEndLine();
        if ($file === false || $start === false || $end === false) {
            return $entry . ' names a method with no source location, so no line can be checked.';
        }

        $lines = file($file, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return 'Could not read ' . $file . '.';
        }

        return $this->contentFailure($entry, $recorded, $lines, $start, $end);
    }

    /**
     * List the pins that have no record and the records that have no pin.
     *
     * @param  list<string> $pins     Line pinned entries of infection.json5
     * @param  list<string> $recorded Entries of infection-pins.json
     * @return list<string> One message per entry present on one side only
     */
    private function pairingFailures(array $pins, array $recorded): array
    {
        $failures = [];
        foreach (array_diff(array_unique($pins), $recorded) as $entry) {
            $failures[] = $entry . ' is pinned in infection.json5 but has no record in infection-pins.json.';
        }

        foreach (array_diff($recorded, $pins) as $entry) {
            $failures[] = $entry . ' is recorded in infection-pins.json but is no longer pinned in infection.json5.';
        }

        return $failures;
    }

    public function testEveryLinePinnedIgnoreStaysInsideItsMethod(): void
    {
        // Some ignore entries in infection.json5 carry a line so that the other
        // killable mutants of the same method keep their signal. Adding lines
        // above such a method moves the code out from under the pin without a
        // word, and the ignored mutant comes back as escaped under the name of
        // a method nobody touched. This was read by hand until 2026-08-24, when
        // a 12 line addition to Connection.php moved transaction::495 and the
        // mutation baseline reported it as a regression.
        //
        // A pin that drifts onto another line of the same method stays inside
        // the range checked here; the test below catches it by the content of
        // the line. An entry carrying an fnmatch wildcard names no single line
        // at all, and dev-runbook.md 5 asks for it to be read by hand. A pin
        // that stops matching altogether -- IgnoreConfig compares
        // identifiers case sensitively and takes no declaring class into
        // account, where the reflection below folds both -- is loud instead:
        // the mutant escapes and the mutation baseline exits non zero.
        $failures = [];
        foreach ($this->linePins() as $entry) {
            $failure = $this->pinFailure($entry);
            if ($failure !== null) {
                $failures[] = $failure;
            }
        }

        self::assertSame([], $failures, 'Stale line pins in infection.json5: ' . implode(' / ', $failures));
    }

    public function testEveryLinePinStillPointsAtItsRecordedLine(): void
    {
        // The range check above lets a pin slide onto another line of the same
        // method: a docblock grows above it and the pin lands on the line before
        // the one it was written for. Infection then ignores the wrong mutant
        // and the Ignore check, a run of several minutes, is the first to say.
        // Each pin is recorded with the text of its line and how many lines
        // with that text come before it in the method, so landing on a line
        // that reads the same is caught too. One move stays invisible: a line
        // identical to the pinned one inserted directly above it leaves both
        // the text and the count where they were.
        $pins     = $this->linePins();
        $recorded = $this->recordedLines();
        $failures = $this->pairingFailures($pins, array_keys($recorded));
        foreach ($recorded as $entry => $line) {
            // Entries on one side only are reported above, and a pin outside
            // its method by the range check.
            if (!\in_array($entry, $pins, true) || $this->pinFailure($entry) !== null) {
                continue;
            }

            $failure = $this->pinContentFailure($entry, $line);
            if ($failure !== null) {
                $failures[] = $failure;
            }
        }

        self::assertSame(
            [],
            $failures,
            'Line pins out of step with infection-pins.json: ' . implode(' / ', $failures),
        );
    }

    public function testTheContentCheckReportsAPinThatMovedInsideItsMethod(): void
    {
        // Feeds the check the lines of a file directly, so each way of moving is
        // tried without touching src. The method spans lines 2 to 7 and the pin
        // is line 5, the second `return null;`.
        $entry    = 'Acme\\Thing::find::5';
        $recorded = ['line' => 'return null;', 'nth' => 1];
        $original = [
            '',
            '    private function find(int $key): ?int',
            '    {',
            '        return null;',
            '        return null;',
            '        return $key;',
            '    }',
        ];

        self::assertNull($this->contentFailure($entry, $recorded, $original, 2, 7));

        // A line added inside the method above the pin. Line 5 now holds the
        // first `return null;`, which reads exactly like the pinned one.
        $inside = [...\array_slice($original, 0, 3), '        $key++;', ...\array_slice($original, 3)];
        self::assertSame('return null;', trim($inside[4]));
        self::assertSame(
            $entry . ' was recorded against occurrence 2 of `return null;`, which now sits at line 6. '
            . 'Move the pin there in infection.json5 and infection-pins.json.',
            $this->contentFailure($entry, $recorded, $inside, 2, 8),
        );

        // A line added above the method moves the method and the pin together.
        $above = ['', ...$original];
        self::assertStringContainsString(
            'now sits at line 6.',
            (string) $this->contentFailure($entry, $recorded, $above, 3, 8),
        );

        // A line removed above the pin: line 5 now holds `return $key;`.
        $removed = [...\array_slice($original, 0, 2), ...\array_slice($original, 3)];
        self::assertStringContainsString(
            'now sits at line 4.',
            (string) $this->contentFailure($entry, $recorded, $removed, 2, 6),
        );

        // The pinned line itself rewritten.
        $rewritten = [...\array_slice($original, 0, 4), '        return 0;', ...\array_slice($original, 5)];
        self::assertSame(
            $entry . ' was recorded against occurrence 2 of `return null;`, which the method no longer holds. '
            . 'Re-read whether the ignore still holds, then update infection.json5 and infection-pins.json.',
            $this->contentFailure($entry, $recorded, $rewritten, 2, 7),
        );

        // Indentation and a carriage return do not count as a change.
        $reindented = [...\array_slice($original, 0, 4), "\treturn null;\r", ...\array_slice($original, 5)];
        self::assertNull($this->contentFailure($entry, $recorded, $reindented, 2, 7));

        // The known blind spot: an identical line inserted directly above the
        // pin leaves both the text and the count of line 5 as recorded.
        $twin = [...\array_slice($original, 0, 4), '        return null;', ...\array_slice($original, 4)];
        self::assertNull($this->contentFailure($entry, $recorded, $twin, 2, 8));
    }

    public function testEveryPinNeedsARecordAndEveryRecordAPin(): void
    {
        self::assertSame([], $this->pairingFailures(['A::a::1', 'A::a::1', 'B::b::2'], ['A::a::1', 'B::b::2']));
        self::assertSame(
            ['B::b::2 is pinned in infection.json5 but has no record in infection-pins.json.'],
            $this->pairingFailures(['A::a::1', 'B::b::2'], ['A::a::1']),
        );
        self::assertSame(
            ['C::c::3 is recorded in infection-pins.json but is no longer pinned in infection.json5.'],
            $this->pairingFailures(['A::a::1'], ['A::a::1', 'C::c::3']),
        );
    }

    public function testTheConfigStillDeclaresLinePinnedIgnores(): void
    {
        // Without this the guard above passes on an empty list, which is what
        // it would produce if the ignore lists moved under the parser.
        self::assertNotSame(
            [],
            $this->linePins(),
            'No line pinned ignore entry was read from infection.json5. Delete this test together with the '
            . 'last pin if it was removed on purpose; otherwise the parser stopped seeing them.',
        );
    }

    public function testTheScannerReportsAPinThatLeftItsMethod(): void
    {
        // Guards the assertion above against the other way of becoming vacuous:
        // a pinFailure() that returned null for everything would keep the suite
        // green forever. This class is its own fixture, so the case does not
        // move when src does.
        $line = new ReflectionMethod(self::class, 'pinFailure')->getStartLine();
        if ($line === false) {
            self::fail('pinFailure() reported no source location.');
        }

        self::assertNull($this->pinFailure(self::class . '::pinFailure::' . $line));
        self::assertStringContainsString(
            'is outside',
            (string) $this->pinFailure(self::class . '::pinFailure::1'),
        );
        self::assertStringContainsString(
            'is outside',
            (string) $this->pinFailure(self::class . '::pinFailure::' . ($line + 1000)),
        );
        self::assertStringContainsString(
            'does not exist',
            (string) $this->pinFailure(self::class . '::noSuchMethod::1'),
        );
        // The digit check is the only thing standing between a line that lost
        // characters and a plausible looking number: (int) '181O' is 181, which
        // lands inside a method and would be reported as healthy.
        self::assertStringContainsString(
            'is not a line number',
            (string) $this->pinFailure(self::class . '::pinFailure::' . $line . 'O'),
        );
        // An entry may name a class PHP compiled in, which reports no lines at
        // all. Comparing against false would read as a range starting nowhere.
        self::assertStringContainsString(
            'no source location',
            (string) $this->pinFailure('DateTimeImmutable::format::1'),
        );
    }

    public function testBothIgnoreListsAreRead(): void
    {
        // The global-ignore branch is not reachable from the config as it
        // stands today, so nothing else would notice if it were removed. This
        // feeds the shapes a mutators section can hold straight to the reader.
        $entries = $this->entriesIn([
            'global-ignore'                 => ['Acme\\Thing::global::7', 'Acme\\Thing::other'],
            'global-ignoreSourceCodeByRegex' => ['/nothing/'],
            '@default'                      => true,
            'CastString'                    => ['ignore' => ['Acme\\Thing::mutator::9']],
            'TrueValue'                     => ['ignoreSourceCodeByRegex' => ['/nothing/']],
            'Coalesce'                      => ['ignore' => [42]],
        ]);

        self::assertSame(
            ['Acme\\Thing::global::7', 'Acme\\Thing::other', 'Acme\\Thing::mutator::9'],
            $entries,
        );
    }

    public function testWildcardEntriesAreLeftToInfection(): void
    {
        // IgnoreConfig::isIgnored() runs every entry through fnmatch(), so all
        // three of these name a set of lines rather than one. Reporting them as
        // "not a line number" would be a false alarm.
        self::assertTrue($this->isCheckablePin('Acme\\Thing::method::42'));
        self::assertFalse($this->isCheckablePin('Acme\\Thing::method'));
        self::assertFalse($this->isCheckablePin('Acme\\Thing::method::4*'));
        self::assertFalse($this->isCheckablePin('Acme\\Thing::method::4?'));
        self::assertFalse($this->isCheckablePin('Acme\\Thing::method::[0-9]2'));
        self::assertFalse($this->isCheckablePin('Acme\\Thing::method::42::7'));
    }
}
