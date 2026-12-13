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
     * @return array<string, array{line: string, nth: int, count: int}> Recorded line keyed by entry
     */
    private function recordedLines(): array
    {
        $contents = file_get_contents(self::RECORDED);
        if ($contents === false) {
            self::fail('Could not read ' . self::RECORDED);
        }

        $duplicates = $this->duplicateKeys($contents);
        if ($duplicates !== []) {
            self::fail('infection-pins.json records ' . implode(', ', $duplicates) . ' more than once.');
        }

        $document = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        $pins     = \is_array($document) ? $document['pins'] ?? null : null;
        if (!\is_array($pins)) {
            self::fail('infection-pins.json has no pins object.');
        }

        $recorded = [];
        foreach ($pins as $entry => $line) {
            $record = $this->recordedLine($line);
            if ($record === null) {
                self::fail('infection-pins.json holds a malformed record for ' . $entry . '.');
            }

            $recorded[(string) $entry] = $record;
        }

        return $recorded;
    }

    /**
     * List the entries that appear as a key more than once in the record file.
     *
     * json_decode() keeps the last of two equal keys without a word, so a
     * record written twice would otherwise be checked only in its last form.
     *
     * @param  string       $contents Raw text of infection-pins.json
     * @return list<string> Entries recorded more than once
     */
    private function duplicateKeys(string $contents): array
    {
        preg_match_all('/"([^"\n]+::[^"\n]+::[^"\n]+)"\s*:/', $contents, $matches);
        $counts = array_count_values($matches[1]);

        return array_keys(array_filter($counts, static fn (int $count): bool => $count > 1));
    }

    /**
     * Read one record of infection-pins.json.
     *
     * @param  mixed                                          $line Decoded record
     * @return array{line: string, nth: int, count: int}|null The recorded line, its position among lines that read the same and their number, or null when malformed
     */
    private function recordedLine(mixed $line): ?array
    {
        $text  = \is_array($line) ? $line['line'] ?? null : null;
        $nth   = \is_array($line) ? $line['nth'] ?? null : null;
        $count = \is_array($line) ? $line['count'] ?? null : null;
        if (!\is_string($text) || !\is_int($nth) || !\is_int($count) || $nth < 0 || $nth >= $count) {
            return null;
        }

        return ['line' => $text, 'nth' => $nth, 'count' => $count];
    }

    /**
     * List the lines of a method that read the same as a recorded line.
     *
     * Lines are compared trimmed, so indentation and a carriage return left by
     * a checkout with CRLF endings do not count as a change.
     *
     * @param  list<string> $lines Source lines of the file, line endings stripped
     * @param  int          $start First line of the method
     * @param  int          $end   Last line of the method
     * @param  string       $text  Recorded line, trimmed
     * @return list<int>    Line numbers in order
     */
    private function sameTextLines(array $lines, int $start, int $end, string $text): array
    {
        $numbers = [];
        for ($number = $start; $number <= $end; $number++) {
            if (trim($lines[$number - 1] ?? '') === $text) {
                $numbers[] = $number;
            }
        }

        return $numbers;
    }

    /**
     * Describe why a pin has to be read again against the line it was recorded against.
     *
     * A new line number is only suggested when exactly one line reads the
     * same, before and after. With more than one, the occurrence counted from
     * the top may be a different line from the one the ignore was written
     * for, so the reader is given every candidate and asked to choose.
     *
     * @param  string                                    $entry    An entry that isCheckablePin() accepted
     * @param  array{line: string, nth: int, count: int} $recorded What the entry was recorded to point at
     * @param  list<string>                              $lines    Source lines of the file, line endings stripped
     * @param  int                                       $start    First line of the method
     * @param  int                                       $end      Last line of the method
     * @return string|null                               Why the pin has to be read again, or null when the line, nth and count match the record
     */
    private function contentFailure(string $entry, array $recorded, array $lines, int $start, int $end): ?string
    {
        $pinned     = (int) substr($entry, (int) strrpos($entry, '::') + 2);
        $matches    = $this->sameTextLines($lines, $start, $end, $recorded['line']);
        $occurrence = ($recorded['count'] === 1 ? 'the only line'
            : 'occurrence ' . ($recorded['nth'] + 1) . ' of ' . $recorded['count'] . ' lines')
            . ' reading `' . $recorded['line'] . '`';
        if ($matches === []) {
            return $entry . ' was recorded against ' . $occurrence . ', and the method no longer holds any. '
                . 'Re-read whether the ignore still holds, then update infection.json5 and infection-pins.json.';
        }

        $sameCount = \count($matches) === $recorded['count'];
        if ($sameCount && $matches[$recorded['nth']] === $pinned) {
            return null;
        }

        if ($sameCount && $recorded['count'] === 1) {
            return $entry . ' was recorded against ' . $occurrence . ', which now sits at line ' . $matches[0]
                . '. If that is the line the ignore is meant for, move the pin there in infection.json5 and infection-pins.json.';
        }

        return $entry . ' was recorded against ' . $occurrence . ', and the method now has '
            . \count($matches) . (\count($matches) === 1 ? ', at line ' : ', at lines ')
            . implode(', ', $matches) . '. Read which one the ignore is meant '
            . 'for and whether it still holds, then update the line number, nth and count in infection.json5 and '
            . 'infection-pins.json.';
    }

    /**
     * Compare a pin with what it was recorded to point at, reading its method from the source.
     *
     * @param  string                                    $entry    An entry that isCheckablePin() accepted and pinFailure() passed
     * @param  array{line: string, nth: int, count: int} $recorded What the entry was recorded to point at
     * @return string|null                               Why the pin has to be read again, or null when the line, nth and count match the record
     */
    private function pinContentFailure(string $entry, array $recorded): ?string
    {
        // pinFailure() has already found the method and its lines, so the
        // checks below only narrow the types.
        [$class, $method] = explode('::', $entry);
        $reflection       = new ReflectionMethod($class, $method);
        $file             = $reflection->getFileName();
        $start            = $reflection->getStartLine();
        $end              = $reflection->getEndLine();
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
        // Each pin is recorded with the text of its line, how many lines with
        // that text come before it in the method, and how many there are in
        // all, so landing on a line that reads the same is caught too, and so
        // is adding or removing such a line anywhere in the method. One kind of
        // edit can pass unseen: lines reading the same added and as many
        // removed together, which leaves the count where it was while the
        // pinned position may now hold a different line reading the same.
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
        // tried without touching src. The method spans lines 2 to 7. One pin
        // is line 5, the second of two `return null;`; the other is line 6,
        // the only `return $key;`.
        $original = [
            '',
            '    private function find(int $key): ?int',
            '    {',
            '        return null;',
            '        return null;',
            '        return $key;',
            '    }',
        ];
        $single   = 'Acme\\Thing::find::6';
        $alone    = ['line' => 'return $key;', 'nth' => 0, 'count' => 1];
        $entry    = 'Acme\\Thing::find::5';
        $recorded = ['line' => 'return null;', 'nth' => 1, 'count' => 2];
        $recount  = static fn (string $lines): string => $entry . ' was recorded against occurrence 2 of 2 lines '
            . 'reading `return null;`, and the method now has ' . $lines . '. Read which one the ignore is meant '
            . 'for and whether it still holds, then update the line number, nth and count in infection.json5 and '
            . 'infection-pins.json.';

        self::assertNull($this->contentFailure($single, $alone, $original, 2, 7));
        self::assertNull($this->contentFailure($entry, $recorded, $original, 2, 7));

        // A line added inside the method above the pins. With one line reading
        // the same, the new line number is suggested. With two, line 5 now
        // holds the first `return null;`, which reads exactly like the pinned
        // one, and the candidates are listed instead.
        $inside = [...\array_slice($original, 0, 3), '        $key++;', ...\array_slice($original, 3)];
        self::assertSame(
            $single . ' was recorded against the only line reading `return $key;`, which now sits at '
            . 'line 7. If that is the line the ignore is meant for, move the pin there in infection.json5 and infection-pins.json.',
            $this->contentFailure($single, $alone, $inside, 2, 8),
        );
        self::assertSame('return null;', trim($inside[4]));
        self::assertSame($recount('2, at lines 5, 6'), $this->contentFailure($entry, $recorded, $inside, 2, 8));

        // A line added above the method moves the method and the pinned lines
        // down together, while the pins still name lines 5 and 6.
        $above = ['', ...$original];
        self::assertStringContainsString(
            'now sits at line 7.',
            (string) $this->contentFailure($single, $alone, $above, 3, 8),
        );
        self::assertSame($recount('2, at lines 5, 6'), $this->contentFailure($entry, $recorded, $above, 3, 8));

        // A line removed above the pins: line 5 now holds `return $key;`.
        $removed = [...\array_slice($original, 0, 2), ...\array_slice($original, 3)];
        self::assertStringContainsString(
            'now sits at line 5.',
            (string) $this->contentFailure($single, $alone, $removed, 2, 6),
        );
        self::assertSame($recount('2, at lines 3, 4'), $this->contentFailure($entry, $recorded, $removed, 2, 6));

        // One line reading the same before the edit but two after: the line
        // to move to is no longer the only candidate, so none is suggested.
        $doubled = [...\array_slice($original, 0, 3), '        return $key;', ...\array_slice($original, 3)];
        self::assertSame(
            $single . ' was recorded against the only line reading `return $key;`, and the method now has 2, at '
            . 'lines 4, 7. Read which one the ignore is meant for and whether it still holds, then update the line '
            . 'number, nth and count in infection.json5 and infection-pins.json.',
            $this->contentFailure($single, $alone, $doubled, 2, 8),
        );

        // Indentation and a carriage return do not count as a change.
        $reindented = [...\array_slice($original, 0, 4), "\treturn null;\r", ...\array_slice($original, 5)];
        self::assertNull($this->contentFailure($entry, $recorded, $reindented, 2, 7));

        // Adding or removing a line reading the same changes the count. An
        // identical line inserted directly above the pin leaves line 5 reading
        // the same at the same position from the top.
        $twin = [...\array_slice($original, 0, 4), '        return null;', ...\array_slice($original, 4)];
        self::assertSame(
            $recount('3, at lines 4, 5, 6'),
            $this->contentFailure($entry, $recorded, $twin, 2, 8),
        );

        // One of the two removed: the other one now sits where the run began.
        $removedTwin = [...\array_slice($original, 0, 3), ...\array_slice($original, 4)];
        self::assertSame(
            $recount('1, at line 4'),
            $this->contentFailure($entry, $recorded, $removedTwin, 2, 6),
        );

        // The pinned line itself rewritten.
        $rewritten = [...\array_slice($original, 0, 4), '        return 0;', ...\array_slice($original, 5)];
        self::assertSame($recount('1, at line 4'), $this->contentFailure($entry, $recorded, $rewritten, 2, 7));

        // A line reading the same added below the pin. The pin still holds,
        // but which line it is meant for is asked again rather than guessed.
        $below = [...\array_slice($original, 0, 5), '        return null;', ...\array_slice($original, 5)];
        self::assertSame(
            $recount('3, at lines 4, 5, 6'),
            $this->contentFailure($entry, $recorded, $below, 2, 8),
        );

        // No line reads the same any more.
        $gone = [
            ...\array_slice($original, 0, 3),
            '        return 0;',
            '        return 1;',
            ...\array_slice($original, 5),
        ];
        self::assertSame(
            $entry . ' was recorded against occurrence 2 of 2 lines reading `return null;`, and the method no '
            . 'longer holds any. Re-read whether the ignore still holds, then update infection.json5 and '
            . 'infection-pins.json.',
            $this->contentFailure($entry, $recorded, $gone, 2, 7),
        );

        // The kind of edit that can pass unseen: lines reading the same added
        // and as many removed together keep the count. Here a line separates
        // the two `return null;` and the pin is line 6, the second. The first
        // is removed and a new one is added below the pin, so line 6 still
        // reads `return null;` as the second occurrence, but it is the new
        // line, and the pinned one now sits at line 5.
        $apart    = [
            '',
            '    private function find(int $key): ?int',
            '    {',
            '        return null;',
            '        $key++;',
            '        return null;',
            '        return $key;',
            '    }',
        ];
        $swapped  = [
            ...\array_slice($apart, 0, 3),
            '        $key++;',
            '        return null;',
            '        return null;',
            ...\array_slice($apart, 6),
        ];
        $pinApart = 'Acme\\Thing::find::6';
        self::assertNotSame($apart, $swapped);
        self::assertNull($this->contentFailure($pinApart, $recorded, $apart, 2, 8));
        self::assertNull($this->contentFailure($pinApart, $recorded, $swapped, 2, 8));
    }

    public function testTheContentCheckReadsTheMethodFromTheSource(): void
    {
        // Guards the wiring from an entry to the lines of its method: a
        // pinContentFailure() that returned null for everything would keep
        // the check above green. This class is its own fixture.
        $line = new ReflectionMethod(self::class, 'pinFailure')->getStartLine();
        if ($line === false) {
            self::fail('pinFailure() reported no source location.');
        }

        $entry  = self::class . '::pinFailure::' . $line;
        $header = 'private function pinFailure(string $entry): ?string';

        self::assertNull($this->pinContentFailure($entry, ['line' => $header, 'nth' => 0, 'count' => 1]));
        self::assertStringContainsString(
            'now has 1, at line ' . $line . '.',
            (string) $this->pinContentFailure($entry, ['line' => $header, 'nth' => 0, 'count' => 2]),
        );
        self::assertStringContainsString(
            'no longer holds any',
            (string) $this->pinContentFailure($entry, ['line' => 'return 42;', 'nth' => 0, 'count' => 1]),
        );
    }

    public function testMalformedRecordsAreRefused(): void
    {
        self::assertSame(
            ['line' => 'return null;', 'nth' => 1, 'count' => 2],
            $this->recordedLine(['line' => 'return null;', 'nth' => 1, 'count' => 2]),
        );
        self::assertNull($this->recordedLine('return null;'));
        self::assertNull($this->recordedLine(['nth' => 0, 'count' => 1]));
        self::assertNull($this->recordedLine(['line' => 'x', 'count' => 1]));
        self::assertNull($this->recordedLine(['line' => 'x', 'nth' => 0]));
        self::assertNull($this->recordedLine(['line' => 'x', 'nth' => '0', 'count' => 1]));
        self::assertNull($this->recordedLine(['line' => 'x', 'nth' => -1, 'count' => 1]));
        // nth counts from 0, so it must stay below count.
        self::assertNull($this->recordedLine(['line' => 'x', 'nth' => 1, 'count' => 1]));
    }

    public function testARecordWrittenTwiceIsReported(): void
    {
        $once  = '{"pins": {"A\\\\B::c::1": {"line": "x", "nth": 0, "count": 1}}}';
        $twice = '{"pins": {"A\\\\B::c::1": {"line": "x", "nth": 0, "count": 1}, '
            . '"A\\\\B::c::1": {"line": "y", "nth": 0, "count": 1}}}';

        self::assertSame([], $this->duplicateKeys($once));
        self::assertSame(['A\\\\B::c::1'], $this->duplicateKeys($twice));
        self::assertSame([], $this->duplicateKeys((string) file_get_contents(self::RECORDED)));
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
