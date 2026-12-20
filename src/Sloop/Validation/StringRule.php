<?php

declare(strict_types=1);

namespace Sloop\Validation;

use Closure;
use Generator;
use InvalidArgumentException;
use Normalizer;
use RuntimeException;
use TypeError;

/**
 * Rules for a field whose validated value is a string.
 *
 * Accepts only strings of valid UTF-8; an int or any other type is a type
 * failure (no implicit conversion). Lengths are counted in grapheme clusters
 * unless a rule is given another LengthUnit. A field with chars(), notChars(),
 * minCharClasses(), notContains() or notContainsField() first fails a value
 * with more than 30 combining characters in a row, as the rule combiningRun,
 * and runs no other rule on it (see CombiningRun). The first four, added
 * inside when(), bring combiningRun with them: it runs only while the
 * condition holds and stops only the rules of that when(). Each when() checks
 * it on its own, and when the field's own rules check it too, the field's
 * check runs first and stops the field. A message: given to those rules does
 * not apply to combiningRun; the field's message() does. A flag: given to them
 * is not raised by combiningRun either, and combiningRun takes no flag.
 *
 * @extends FieldRule<string, string>
 */
final class StringRule extends FieldRule
{
    /**
     * Whether the combiningRun rule has been added, by the first rule that needs it.
     *
     * @var bool
     */
    private bool $combiningRun = false;

    /**
     * Use this value when the field is empty.
     *
     * The default is returned as is; the declared rules are not applied to it.
     *
     * @param  string                   $value Value to use for an empty field
     * @return self
     * @throws InvalidArgumentException When the value is not valid UTF-8
     * @throws \LogicException          When the field is required or a default has already been declared
     */
    #[\NoDiscard('StringRule::default() returns a new rule. The original is not modified.')]
    public function default(string $value): self
    {
        return $this->withDefault(self::checkedDefault($value));
    }

    /**
     * Prepare a value a container declares as the default of this field.
     *
     * @param  mixed                    $value Value the container's default holds for this field, not empty
     * @return mixed
     * @throws InvalidArgumentException When the value is not a string, or not valid UTF-8
     */
    protected function prepareDefault(mixed $value): mixed
    {
        if (!\is_string($value)) {
            throw self::refusedDefault('a string', $value);
        }

        return self::checkedDefault($value);
    }

    /**
     * Refuse a default that is not valid UTF-8, which no input can give the field.
     *
     * @param  string                   $value Default as declared
     * @return string
     * @throws InvalidArgumentException When the default is not valid UTF-8
     */
    private static function checkedDefault(string $value): string
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('The default of string() must be valid UTF-8.');
        }

        return $value;
    }

    /**
     * Fail when the value is shorter than given.
     *
     * @param  int                      $min     Minimum length
     * @param  string|null              $message Message for this rule only
     * @param  LengthUnit               $unit    Unit the length is counted in
     * @param  string|null              $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return self
     * @throws InvalidArgumentException When $min is negative, or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     */
    #[\NoDiscard('StringRule::minLength() returns a new rule. The original is not modified.')]
    public function minLength(int $min, ?string $message = null, LengthUnit $unit = LengthUnit::Graphemes, ?string $flag = null): self
    {
        self::assertLength($min);

        return $this->withCheck('minLength', ['min' => $min, 'unit' => $unit->value], static fn (string $value): bool => $unit->length($value) >= $min, $message, flag: $flag);
    }

    /**
     * Fail when the value is longer than given.
     *
     * @param  int                      $max     Maximum length
     * @param  string|null              $message Message for this rule only
     * @param  LengthUnit               $unit    Unit the length is counted in
     * @param  string|null              $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return self
     * @throws InvalidArgumentException When $max is negative, or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     */
    #[\NoDiscard('StringRule::maxLength() returns a new rule. The original is not modified.')]
    public function maxLength(int $max, ?string $message = null, LengthUnit $unit = LengthUnit::Graphemes, ?string $flag = null): self
    {
        self::assertLength($max);

        return $this->withCheck('maxLength', ['max' => $max, 'unit' => $unit->value], static fn (string $value): bool => $unit->length($value) <= $max, $message, flag: $flag);
    }

    /**
     * Fail unless the value has exactly the given length.
     *
     * @param  int                      $length  Required length
     * @param  string|null              $message Message for this rule only
     * @param  LengthUnit               $unit    Unit the length is counted in
     * @param  string|null              $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return self
     * @throws InvalidArgumentException When $length is negative, or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     */
    #[\NoDiscard('StringRule::exactLength() returns a new rule. The original is not modified.')]
    public function exactLength(int $length, ?string $message = null, LengthUnit $unit = LengthUnit::Graphemes, ?string $flag = null): self
    {
        self::assertLength($length);

        return $this->withCheck('exactLength', ['length' => $length, 'unit' => $unit->value], static fn (string $value): bool => $unit->length($value) === $length, $message, flag: $flag);
    }

    /**
     * Fail unless the length of the value is a multiple of the given size.
     *
     * @param  int                      $size    Block size, at least 1
     * @param  string|null              $message Message for this rule only
     * @param  LengthUnit               $unit    Unit the length is counted in
     * @param  string|null              $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return self
     * @throws InvalidArgumentException When $size is less than 1, or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     */
    #[\NoDiscard('StringRule::blockSize() returns a new rule. The original is not modified.')]
    public function blockSize(int $size, ?string $message = null, LengthUnit $unit = LengthUnit::Graphemes, ?string $flag = null): self
    {
        if ($size < 1) {
            throw new InvalidArgumentException('Block size must be at least 1, got ' . $size . '.');
        }

        return $this->withCheck('blockSize', ['size' => $size, 'unit' => $unit->value], static fn (string $value): bool => $unit->length($value) % $size === 0, $message, flag: $flag);
    }

    /**
     * Fail unless the value matches a regular expression.
     *
     * The pattern is used as given, delimiters and modifiers included. A match
     * that PCRE aborts (e.g. on the backtrack limit) counts as a failure.
     *
     * @param  string                   $pattern PCRE pattern with delimiters
     * @param  string|null              $message Message for this rule only
     * @param  string|null              $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return self
     * @throws InvalidArgumentException When the pattern does not compile, or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     */
    #[\NoDiscard('StringRule::regex() returns a new rule. The original is not modified.')]
    public function regex(string $pattern, ?string $message = null, ?string $flag = null): self
    {
        self::assertPattern($pattern);

        return $this->withCheck('regex', ['pattern' => $pattern], static fn (string $value): bool => preg_match($pattern, $value) === 1, $message, flag: $flag);
    }

    /**
     * Fail unless the value is one of the given strings.
     *
     * @param  array<array-key, string> $values  Accepted values, compared with `===`
     * @param  string|null              $message Message for this rule only
     * @param  string|null              $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return self
     * @throws InvalidArgumentException When $values is empty or holds an empty string or a value not in valid UTF-8, or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     * @throws TypeError                When a value in the list is not a string
     */
    #[\NoDiscard('StringRule::in() returns a new rule. The original is not modified.')]
    public function in(array $values, ?string $message = null, ?string $flag = null): self
    {
        $values = self::assertStringCandidates($values, 'in');

        return $this->withCheck('in', ['values' => $values], static fn (string $value): bool => \in_array($value, $values, true), $message, flag: $flag);
    }

    /**
     * Fail when the value is one of the given strings.
     *
     * @param  array<array-key, string> $values  Rejected values, compared with `===`
     * @param  string|null              $message Message for this rule only
     * @param  string|null              $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return self
     * @throws InvalidArgumentException When $values is empty or holds an empty string or a value not in valid UTF-8, or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     * @throws TypeError                When a value in the list is not a string
     */
    #[\NoDiscard('StringRule::notIn() returns a new rule. The original is not modified.')]
    public function notIn(array $values, ?string $message = null, ?string $flag = null): self
    {
        $values = self::assertStringCandidates($values, 'notIn');

        return $this->withCheck('notIn', ['values' => $values], static fn (string $value): bool => !\in_array($value, $values, true), $message, flag: $flag);
    }

    /**
     * Fail when the value contains any of the given strings.
     *
     * The needle in NFC is looked for in the value as given and in its NFC
     * form, and the needle as given in the value as given:
     * a decomposed `café` contains `café`, `admin` followed by a combining
     * tilde (which NFC turns into `admiñ`) still contains `admin`, and a
     * needle `e` + U+0301 is found in `e` + U+0301 + U+0323 even though NFC
     * reorders those marks. A precomposed `é` does not contain `e`. The value
     * itself is kept as given. With $ignoreCase, the value is also rejected
     * when it contains the needle under Unicode canonical caseless matching
     * (both decomposed, case folded and decomposed again), with the simple
     * folding that maps one character to one: `ÉLAN` contains `élan` and
     * `İ` contains `i`, but `SS` does not contain `ß`. Being decomposed, a
     * precomposed `é` then contains `e`, while `ADMİN` does not contain
     * `admin`: the dot of `İ` sits between `i` and `n`. A value rejected without
     * $ignoreCase is rejected with it too, and the case-sensitive search is
     * run again on the value and needles folded, as given and in NFC, so `Á`
     * is found in a precomposed `á` (U+00E1) + U+0323 and `Ć` in `c` + U+0323
     * + U+0301. When combining marks follow a letter that NFC composes in one
     * case but not the other, the result can still depend on the case the
     * needle or the value is written in: `ĥ` is found in `H` + U+0331 +
     * U+0302 but not in `h` + U+0331 + U+0302, which NFC turns into `ẖ` +
     * U+0302. Writing the iota subscript (U+0345) as a capital `Ι` can change
     * it too: `ᾀ` is found in `ᾀ` + U+0301 but `ἈΙ` is not. Full-width and half-width
     * characters stay different (`ＰＡＳＳ` does not contain `pass`), and
     * `ad` + U+200B + `min` and `a` + U+0301 + `dmin` do not contain `admin`.
     *
     * @param  list<string>             $needles    Strings the value must not contain (keys are ignored)
     * @param  bool                     $ignoreCase Treat upper and lower case as the same
     * @param  string|null              $message    Message for this rule only
     * @param  string|null              $flag       Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return self
     * @throws InvalidArgumentException When $needles is empty, a needle is empty, not valid UTF-8 or has more than 30 combining characters in a row, or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     * @throws TypeError                When a needle is not a string
     */
    #[\NoDiscard('StringRule::notContains() returns a new rule. The original is not modified.')]
    public function notContains(array $needles, bool $ignoreCase = false, ?string $message = null, ?string $flag = null): self
    {
        self::assertNotEmpty($needles, 'notContains');
        $values = [];
        foreach ($needles as $needle) {
            try {
                self::assertNeedle($needle, \count($values));
            } catch (TypeError $e) {
                // The engine's message names the private helper; say which needle it was by
                // position, not by key, so nothing from the array itself reaches the message.
                throw new TypeError('notContains() needs strings, got ' . get_debug_type($needle) . ' at position ' . \count($values) . '.', previous: $e);
            }
            $values[] = $needle;
        }

        return $this->withCombiningRun()->withCheck('notContains', ['values' => $values], self::absentFrom($values, $ignoreCase), $message, flag: $flag);
    }

    /**
     * Fail when the value contains the validated value of another field.
     *
     * Made for the sign-up form that keeps a password from holding the user
     * name sent with it. The value is searched the way notContains() searches
     * it, with the other field's value as the one string not to contain, so
     * the same notes on NFC and on case apply. The other field is a sibling
     * string() field; any other type is refused when the Validator is built,
     * as is the field naming itself. Its value is the one validation produced,
     * after its sanitizers.
     *
     * The rule is not evaluated when this field is empty, or when the other
     * field failed a rule of its own; an empty other field is compared by its
     * default, and passes when it has none or its default is ''. The field
     * also fails, without being searched, when the other field's value has a
     * run of more than 30 combining characters, which no ordinary text has
     * and which would make normalizing it slow; the value itself is checked
     * for such a run first, as for notContains().
     *
     * The search takes time in the product of both lengths, so the field
     * must also declare maxLength() or exactLength() counted in
     * LengthUnit::Codepoints or LengthUnit::Bytes (grapheme clusters bound
     * nothing: one can hold any number of code points), or the Validator
     * refuses it when it is built. A value that fails maxLength() or
     * exactLength() is not searched.
     *
     * @param  string                   $field      Name of the other field
     * @param  bool                     $ignoreCase Treat upper and lower case as the same
     * @param  string|null              $message    Message for this rule only
     * @param  string|null              $flag       Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return self
     * @throws InvalidArgumentException When the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     */
    #[\NoDiscard('StringRule::notContainsField() returns a new rule. The original is not modified.')]
    public function notContainsField(string $field, bool $ignoreCase = false, ?string $message = null, ?string $flag = null): self
    {
        return $this->withCombiningRun()->withFieldComparison(
            'notContainsField',
            $field,
            $message,
            // The other side is null only when that field was empty without a default. A value
            // normalizing would take quadratic time on is refused unread rather than searched.
            static fn (string $own, mixed $other): bool => !\is_string($other) || $other === ''
                || (CombiningRun::allows($other) && self::absentFrom([$other], $ignoreCase)($own)),
            true,
            $flag,
        );
    }

    /**
     * Fail unless every character of the value belongs to one of the given sets.
     *
     * A string in $sets lists characters to allow, split into grapheme
     * clusters: a character of the value passes when it equals one of them
     * (both compared in NFC, so a decomposed `é` matches a listed `é`) or when
     * every code point of it is in one of the CharSets (Chars cases or an
     * application's own; see CharSet for what a pattern may hold).
     *
     * @param  list<CharSet|string>     $sets    Allowed character sets and listed characters; the value may mix characters from all of them
     * @param  string|null              $message Message for this rule only
     * @param  string|null              $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return self
     * @throws InvalidArgumentException When $sets is empty, a listed string is empty, not valid UTF-8 or has more than 30 combining characters in a row, a CharSet pattern is unsafe to join (see CharSet), or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     * @throws RuntimeException         When ICU cannot split a listed string into grapheme clusters
     * @throws TypeError                When an entry is neither a CharSet nor a string
     */
    #[\NoDiscard('StringRule::chars() returns a new rule. The original is not modified.')]
    public function chars(array $sets, ?string $message = null, ?string $flag = null): self
    {
        self::assertNotEmpty($sets, 'chars');
        [$class, $names, $listed] = self::readSets($sets, 'chars');
        $clusters                 = [];
        foreach ($listed as $string) {
            $clusters += self::clusterSet($string);
        }

        $pattern = '/\A[' . $class . ']+\z/u';
        if ($clusters === []) {
            $passes = static fn (string $value): bool => preg_match($pattern, $value) === 1;
        } else {
            $passes = static fn (string $value): bool => self::eachClusterAllowed($value, $class === '' ? null : $pattern, $clusters);
        }

        return $this->withCombiningRun()->withCheck('chars', ['chars' => $names, 'listed' => $listed], $passes, $message, flag: $flag);
    }

    /**
     * Fail when any character of the value belongs to one of the given sets.
     *
     * A CharSet matches any code point of the value. A string in $sets
     * lists characters to reject, split into grapheme clusters. A listed
     * character of one code point before or after NFC (a decomposed `é`
     * counts) matches that code point anywhere in the value or in its NFC
     * form, inside a grapheme cluster too: a listed `>` rejects `>` followed
     * by U+0338, which NFC turns into `≯` (not `≯` itself, which holds no
     * `>`), a listed `l` rejects `l̃` (l followed by a combining tilde), and a
     * listed "\n" rejects a CR LF pair. A listed character of more code points
     * matches only a whole grapheme cluster: an emoji with a skin tone, or a
     * listed "\r\n", which then rejects the pair but not a lone CR or LF (list
     * "\r" and "\n" apart, or use Chars::Newlines). Chars::Emoji used here
     * also rejects `©` `™` `®` and the zero width joiner (see Chars::Emoji).
     *
     * @param  list<CharSet|string>     $sets    Rejected character sets and listed characters
     * @param  string|null              $message Message for this rule only
     * @param  string|null              $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return self
     * @throws InvalidArgumentException When $sets is empty, a listed string is empty, not valid UTF-8 or has more than 30 combining characters in a row, a CharSet pattern is unsafe to join (see CharSet), or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     * @throws RuntimeException         When ICU cannot split a listed string into grapheme clusters
     * @throws TypeError                When an entry is neither a CharSet nor a string
     */
    #[\NoDiscard('StringRule::notChars() returns a new rule. The original is not modified.')]
    public function notChars(array $sets, ?string $message = null, ?string $flag = null): self
    {
        self::assertNotEmpty($sets, 'notChars');
        [$class, $names, $listed] = self::readSets($sets, 'notChars');
        [$codePoints, $clusters]  = self::splitListed($listed);
        $pattern                  = '/[' . $class . ']/u';
        $listedPattern            = '/[' . $codePoints . ']/u';

        return $this->withCombiningRun()->withCheck('notChars', ['chars' => $names, 'listed' => $listed], static function (string $value) use ($pattern, $class, $listedPattern, $codePoints, $clusters): bool {
            if ($class !== '' && preg_match($pattern, $value) !== 0) {
                return false;
            }
            // Both forms: NFC composes some listed characters away (`>` and
            // U+0338 become `≯`) and composes others into place (a decomposed
            // `é`), so either form alone lets a listed character through.
            if ($codePoints !== '' && (preg_match($listedPattern, $value) !== 0 || preg_match($listedPattern, self::nfc($value)) !== 0)) {
                return false;
            }

            foreach ($clusters === [] ? [] : self::clusters($value) as $cluster) {
                if (isset($clusters[self::nfc($cluster)])) {
                    return false;
                }
            }

            return true;
        }, $message, flag: $flag);
    }

    /**
     * Fail unless the value has characters from at least the given number of sets.
     *
     * Each element of $sets is one kind: a CharSet counts when any code
     * point of the value is in it, and a string counts once when any grapheme
     * cluster of the value equals one of its characters (compared in NFC).
     * Overlapping sets count independently: with [Chars::Alpha,
     * Chars::Uppercase], `ABC` uses both.
     *
     * @param  int                      $min     Minimum number of kinds the value must use
     * @param  list<CharSet|string>     $sets    The kinds to count
     * @param  string|null              $message Message for this rule only
     * @param  string|null              $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return self
     * @throws InvalidArgumentException When $sets is empty or names a set twice, $min is below 1 or above the number of sets, a listed string is empty, not valid UTF-8 or has more than 30 combining characters in a row, a CharSet pattern is unsafe to join (see CharSet), or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     * @throws RuntimeException         When ICU cannot split a listed string into grapheme clusters
     * @throws TypeError                When an entry is neither a CharSet nor a string
     */
    #[\NoDiscard('StringRule::minCharClasses() returns a new rule. The original is not modified.')]
    public function minCharClasses(int $min, array $sets, ?string $message = null, ?string $flag = null): self
    {
        self::assertNotEmpty($sets, 'minCharClasses');
        if ($min < 1) {
            throw new InvalidArgumentException('minCharClasses() needs a minimum of at least 1, got ' . $min . '.');
        }
        if ($min > \count($sets)) {
            throw new InvalidArgumentException('minCharClasses() needs a minimum of at most ' . \count($sets) . ' (the number of sets given), got ' . $min . '.');
        }
        [, $names, $listed, $setPatterns] = self::readSets($sets, 'minCharClasses');
        if (\count(array_unique($names)) !== \count($names) || \count(array_unique($listed)) !== \count($listed)) {
            throw new InvalidArgumentException('minCharClasses() needs each set at most once.');
        }

        $patterns    = array_map(static fn (string $pattern): string => '/[' . $pattern . ']/u', $setPatterns);
        $listedKinds = array_map(self::clusterSet(...), $listed);

        return $this->withCombiningRun()->withCheck('minCharClasses', ['min' => $min, 'chars' => $names, 'listed' => $listed], static function (string $value) use ($min, $patterns, $listedKinds): bool {
            $used = self::countListedKinds($value, $listedKinds);
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $value) === 1) {
                    ++$used;
                }
            }

            return $used >= $min;
        }, $message, flag: $flag);
    }

    /**
     * Fail unless the value is an email address (FILTER_VALIDATE_EMAIL).
     *
     * @param  bool                     $dns     Also require an MX record for the domain (a DNS lookup per value)
     * @param  string|null              $message Message for this rule only
     * @param  string|null              $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return self
     * @throws InvalidArgumentException When the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     */
    #[\NoDiscard('StringRule::email() returns a new rule. The original is not modified.')]
    public function email(bool $dns = false, ?string $message = null, ?string $flag = null): self
    {
        return $this->withCheck('email', [], static function (string $value) use ($dns): bool {
            if (filter_var($value, \FILTER_VALIDATE_EMAIL) === false) {
                return false;
            }

            if (!$dns) {
                return true;
            }
            $at = strrpos($value, '@');

            return $at !== false && checkdnsrr(substr($value, $at + 1), 'MX');
        }, $message, flag: $flag);
    }

    /**
     * Fail unless the value is a URL whose scheme is one of the given schemes.
     *
     * @param  array<array-key, string> $schemes Accepted schemes, compared case-insensitively; the keys are not used
     * @param  string|null              $message Message for this rule only
     * @param  string|null              $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return self
     * @throws InvalidArgumentException When $schemes is empty, or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     * @throws TypeError                When a scheme is not a string
     */
    #[\NoDiscard('StringRule::url() returns a new rule. The original is not modified.')]
    public function url(array $schemes = ['http', 'https'], ?string $message = null, ?string $flag = null): self
    {
        $schemes  = self::assertStrings($schemes, 'url');
        $accepted = array_map(strtolower(...), $schemes);

        return $this->withCheck('url', ['schemes' => $schemes], static function (string $value) use ($accepted): bool {
            if (filter_var($value, \FILTER_VALIDATE_URL) === false) {
                return false;
            }
            $scheme = parse_url($value, \PHP_URL_SCHEME);

            return \is_string($scheme) && \in_array(strtolower($scheme), $accepted, true);
        }, $message, flag: $flag);
    }

    /**
     * Fail unless the value is an IPv4 or IPv6 address.
     *
     * @param  string|null              $message Message for this rule only
     * @param  string|null              $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return self
     * @throws InvalidArgumentException When the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     */
    #[\NoDiscard('StringRule::ip() returns a new rule. The original is not modified.')]
    public function ip(?string $message = null, ?string $flag = null): self
    {
        return $this->withCheck('ip', [], static fn (string $value): bool => filter_var($value, \FILTER_VALIDATE_IP) !== false, $message, flag: $flag);
    }

    /**
     * Accept a string of valid UTF-8.
     *
     * @param  mixed               $value Raw value
     * @return string|TypeMismatch
     */
    protected function coerce(mixed $value): string|TypeMismatch
    {
        return \is_string($value) && mb_check_encoding($value, 'UTF-8') ? $value : new TypeMismatch();
    }

    /**
     * Rule name reported on a type failure.
     *
     * @return string
     */
    protected function typeRule(): string
    {
        return 'string';
    }

    /**
     * Add the combiningRun rule once, ahead of every other rule of the field
     * (inside when(), ahead of the other rules of that when()).
     *
     * chars(), notChars(), minCharClasses(), notContains() and notContainsField() call this.
     * Normalizing a long run of combining characters takes time quadratic in
     * its length, so a value with a run longer than 30 (see CombiningRun)
     * fails here, before anything is normalized, and no other rule of the
     * field (or of that when()) runs on it.
     *
     * @return self
     */
    private function withCombiningRun(): self
    {
        if ($this->combiningRun) {
            return $this;
        }

        $copy               = $this->withSizeCheck('combiningRun', [], CombiningRun::allows(...), null);
        $copy->combiningRun = true;

        return $copy;
    }

    /**
     * This rule without the mark that the combiningRun rule has been added.
     *
     * @return static
     */
    protected function withoutRuleMarks(): static
    {
        $copy               = clone $this;
        $copy->combiningRun = false;

        return $copy;
    }

    /**
     * Split character sets into a character class and the listed characters.
     *
     * @param  array<array-key, mixed>                                 $sets Character sets and listed characters
     * @param  string                                                  $rule Rule name for the message
     * @return array{string, list<string>, list<string>, list<string>} Joined class, set names, listed strings, and each set's pattern
     * @throws InvalidArgumentException                                When a listed string is empty, not valid UTF-8 or has more than 30 combining characters in a row, or a CharSet pattern is unsafe to join (see CharSet)
     * @throws TypeError                                               When an entry is neither a CharSet nor a string
     */
    private static function readSets(array $sets, string $rule): array
    {
        $class    = '';
        $names    = [];
        $listed   = [];
        $patterns = [];
        $position = 0;
        foreach ($sets as $set) {
            if (!$set instanceof CharSet && !\is_string($set)) {
                throw new TypeError($rule . '() needs CharSet instances or strings, got ' . get_debug_type($set) . ' at position ' . $position . '.');
            }
            ++$position;
            if ($set instanceof CharSet) {
                // Read each method once: an application set is code the rule
                // does not control, and what was checked must be what is used.
                $name       = $set->name();
                $pattern    = $set instanceof Chars ? $set->pattern() : self::applicationPattern($set->pattern(), $name, $rule);
                $class     .= $pattern;
                $names[]    = $name;
                $patterns[] = $pattern;

                continue;
            }
            if ($set === '') {
                throw new InvalidArgumentException($rule . '() needs at least one character in each listed string.');
            }
            if (!mb_check_encoding($set, 'UTF-8')) {
                throw new InvalidArgumentException($rule . '() needs listed characters in valid UTF-8.');
            }
            if (!CombiningRun::allows($set)) {
                // A value holding it would fail combiningRun first, so the listing would never take effect.
                throw new InvalidArgumentException($rule . '() needs listed characters with at most ' . CombiningRun::MAX_RUN . ' combining characters in a row.');
            }
            $listed[] = $set;
        }

        return [$class, $names, $listed, $patterns];
    }

    /**
     * The pattern of an application CharSet, written back in a form that is safe to join.
     *
     * @param  string                   $pattern Pattern returned by CharSet::pattern()
     * @param  string                   $name    Name returned by CharSet::name()
     * @param  string                   $rule    Rule name for the message
     * @return string
     * @throws InvalidArgumentException When the name is empty, or the pattern is outside the grammar CharSet describes
     */
    private static function applicationPattern(string $pattern, string $name, string $rule): string
    {
        if ($name === '') {
            throw new InvalidArgumentException($rule . '() cannot use a CharSet whose name is empty.');
        }

        return CharSetPattern::normalize($pattern, $rule . '() cannot use the CharSet ' . $name . ': ');
    }

    /**
     * Split listed characters into single code points and grapheme clusters.
     *
     * A form of one code point, before or after NFC, goes to the code points,
     * and the NFC form is also kept as a grapheme cluster.
     *
     * @param  list<string>                          $listed Listed strings of valid UTF-8
     * @return array{string, array<array-key, true>} Character class contents for the single code points, and every listed cluster in NFC as set keys
     * @throws RuntimeException                      When ICU cannot split a listed string into grapheme clusters
     */
    private static function splitListed(array $listed): array
    {
        $codePoints = '';
        $clusters   = [];
        foreach ($listed as $string) {
            foreach (self::clusters($string) as $cluster) {
                $nfc = self::nfc($cluster);
                // One code point before or after NFC: U+0344 is one code point that
                // NFC splits in two, and a decomposed `é` is two that NFC joins.
                // The NFC form also matches as a whole cluster, so U+0344 still
                // rejects a bare U+0308 U+0301 (a single code point there is
                // already caught by the code points).
                $single = array_filter([$cluster, $nfc], static fn (string $form): bool => mb_strlen($form, 'UTF-8') === 1);
                foreach ($single as $form) {
                    $codePoints .= '\\x{' . dechex(mb_ord($form, 'UTF-8')) . '}';
                }
                $clusters[$nfc] = true;
            }
        }

        return [$codePoints, $clusters];
    }

    /**
     * Whether every grapheme cluster of the value is listed or made only of allowed code points.
     *
     * @param  string                 $value    Valid UTF-8 string
     * @param  string|null            $pattern  Pattern matching a cluster made only of allowed code points, or null when no Chars case was given
     * @param  array<array-key, true> $clusters Listed grapheme clusters in NFC (a digit becomes an int key)
     * @return bool
     * @throws RuntimeException       When ICU cannot split the value
     */
    private static function eachClusterAllowed(string $value, ?string $pattern, array $clusters): bool
    {
        foreach (self::clusters($value) as $cluster) {
            if (isset($clusters[self::nfc($cluster)])) {
                continue;
            }
            if ($pattern === null || preg_match($pattern, $cluster) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * How many of the listed kinds have a grapheme cluster in the value.
     *
     * @param  string                       $value Valid UTF-8 string
     * @param  list<array<array-key, true>> $kinds Each kind's grapheme clusters in NFC
     * @return int
     * @throws RuntimeException             When ICU cannot split the value
     */
    private static function countListedKinds(string $value, array $kinds): int
    {
        if ($kinds === []) {
            return 0;
        }

        $found = [];
        foreach (self::clusters($value) as $cluster) {
            $key = self::nfc($cluster);
            foreach ($kinds as $i => $kind) {
                if (isset($kind[$key])) {
                    $found[$i] = true;
                }
            }
        }

        return \count($found);
    }

    /**
     * The grapheme clusters of a valid UTF-8 string, each in NFC, as set keys.
     *
     * @param  string                 $value Valid UTF-8 string
     * @return array<array-key, true>
     * @throws RuntimeException       When ICU cannot split the value
     */
    private static function clusterSet(string $value): array
    {
        $set = [];
        foreach (self::clusters($value) as $cluster) {
            $set[self::nfc($cluster)] = true;
        }

        return $set;
    }

    /**
     * The grapheme clusters of a valid UTF-8 string, one at a time.
     *
     * Splitting one cluster per call keeps the memory flat; an array of every
     * cluster costs about 64 bytes per character, which a long value turns
     * into a fatal memory error before any rule has failed.
     *
     * @param  string                              $value Valid UTF-8 string
     * @return Generator<int, string, mixed, void>
     * @throws RuntimeException                    When ICU cannot split the value
     */
    private static function clusters(string $value): Generator
    {
        $length = \strlen($value);
        $offset = 0;
        while ($offset < $length) {
            $cluster = grapheme_extract($value, 1, \GRAPHEME_EXTR_COUNT, $offset, $next);
            if (!\is_string($cluster) || $cluster === '' || !\is_int($next)) {
                throw new RuntimeException('Could not split the value into grapheme clusters.');
            }
            $offset = $next;

            yield $cluster;
        }
    }

    /**
     * A valid UTF-8 string in Normalization Form C.
     *
     * @param  string $value Valid UTF-8 string
     * @return string
     */
    private static function nfc(string $value): string
    {
        $normalized = Normalizer::normalize($value);

        return \is_string($normalized) ? $normalized : $value;
    }

    /**
     * Whether a value, as given or in NFC, contains any of the needles.
     *
     * NFC composes a combining mark into the last letter of a needle (`admin`
     * + U+0303 becomes `admiñ`) and reorders marks (e + U+0301 + U+0323
     * becomes U+1EB9 + U+0301), so the value as given is searched too.
     *
     * @param  array{string, string}       $value   A string and its NFC form, from withNfc()
     * @param  list<array{string, string}> $needles Each needle and its NFC form, from withNfc()
     * @return bool
     */
    private static function containsAny(array $value, array $needles): bool
    {
        [$raw, $normalized] = $value;
        foreach ($needles as [$needleRaw, $needleNormalized]) {
            if (str_contains($raw, $needleNormalized) || str_contains($normalized, $needleNormalized) || str_contains($raw, $needleRaw)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A test that passes when the value contains none of the needles, the way notContains() describes.
     *
     * The forms of each needle are built here once; those of the value are
     * built once per value, not once per needle.
     *
     * @param  list<string>          $needles    Valid UTF-8 strings, none of them empty
     * @param  bool                  $ignoreCase Treat upper and lower case as the same
     * @return Closure(string): bool
     */
    private static function absentFrom(array $needles, bool $ignoreCase): Closure
    {
        $plain     = [];
        $caseless  = [];
        $foldedRaw = [];
        $foldedNfc = [];
        foreach ($needles as $needle) {
            $forms   = self::withNfc($needle);
            $plain[] = $forms;
            if ($ignoreCase) {
                $caseless[]  = self::caselessForm($needle);
                $foldedRaw[] = self::withNfc(self::simpleFold($needle));
                $foldedNfc[] = self::withNfc(self::simpleFold($forms[1]));
            }
        }

        if ($ignoreCase) {
            // The case-sensitive search again on the value and needles folded, as given and in NFC,
            // so that the other case of what it finds is found too.
            return static function (string $value) use ($plain, $caseless, $foldedRaw, $foldedNfc): bool {
                $forms = self::withNfc($value);

                return !self::containsAny($forms, $plain)
                    && !self::containsCaseless(self::caselessForm($value), $caseless)
                    && !self::containsAny(self::withNfc(self::simpleFold($value)), $foldedRaw)
                    && !self::containsAny(self::withNfc(self::simpleFold($forms[1])), $foldedNfc);
            };
        }

        return static fn (string $value): bool => !self::containsAny(self::withNfc($value), $plain);
    }

    /**
     * Reject a needle notContains() cannot search for.
     *
     * The string parameter turns a needle of any other type, null included,
     * into a TypeError before anything reads it.
     *
     * @param  string                   $needle   Needle as given
     * @param  int                      $position 0-based position of the needle, for the message
     * @return void
     * @throws InvalidArgumentException When the needle is empty, not valid UTF-8 or has more than 30 combining characters in a row
     * @throws TypeError                When the needle is not a string (raised by the parameter type)
     */
    private static function assertNeedle(string $needle, int $position): void
    {
        if ($needle === '') {
            throw new InvalidArgumentException('notContains() needs at least one character in each value, got an empty string at position ' . $position . '.');
        }
        if (!mb_check_encoding($needle, 'UTF-8')) {
            throw new InvalidArgumentException('notContains() needs values in valid UTF-8, got invalid UTF-8 at position ' . $position . '.');
        }
        if (!CombiningRun::allows($needle)) {
            // A value holding it would fail combiningRun first, so the needle would never be found.
            throw new InvalidArgumentException('notContains() needs values with at most ' . CombiningRun::MAX_RUN . ' combining characters in a row, got more at position ' . $position . '.');
        }
    }

    /**
     * Whether a value in the caseless form contains any of the needles in the same form.
     *
     * @param  string       $value   Value from caselessForm()
     * @param  list<string> $needles Needles from caselessForm()
     * @return bool
     */
    private static function containsCaseless(string $value, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($value, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A valid UTF-8 string in the form of Unicode canonical caseless matching.
     *
     * NFD, then case folding, then NFD again (Unicode 3.13, D145), with the
     * simple folding that maps one character to one. Decomposing first keeps
     * a capital and a small letter from composing differently: `Ι` + U+0308
     * + U+0301 and `ΐ` both become `ι` + U+0308 + U+0301.
     *
     * @param  string $value Valid UTF-8 string
     * @return string
     */
    private static function caselessForm(string $value): string
    {
        return self::nfd(self::simpleFold(self::nfd($value)));
    }

    /**
     * A valid UTF-8 string as given and in NFC, the pair containsAny() searches.
     *
     * @param  string                $value Valid UTF-8 string
     * @return array{string, string}
     */
    private static function withNfc(string $value): array
    {
        return [$value, self::nfc($value)];
    }

    /**
     * A valid UTF-8 string with the simple case folding, which maps one character to one.
     *
     * @param  string $value Valid UTF-8 string
     * @return string
     */
    private static function simpleFold(string $value): string
    {
        return mb_convert_case($value, \MB_CASE_FOLD_SIMPLE, 'UTF-8');
    }

    /**
     * A valid UTF-8 string in Normalization Form D.
     *
     * @param  string $value Valid UTF-8 string
     * @return string
     */
    private static function nfd(string $value): string
    {
        $normalized = Normalizer::normalize($value, Normalizer::FORM_D);

        return \is_string($normalized) ? $normalized : $value;
    }

    /**
     * Reject a negative length bound.
     *
     * @param  int                      $length Length bound
     * @return void
     * @throws InvalidArgumentException When $length is negative
     */
    private static function assertLength(int $length): void
    {
        if ($length < 0) {
            throw new InvalidArgumentException('Length must not be negative, got ' . $length . '.');
        }
    }

    /**
     * Reject an empty candidate list.
     *
     * @param  array<array-key, mixed>  $values Candidates
     * @param  string                   $rule   Rule name for the message
     * @return void
     * @throws InvalidArgumentException When $values is empty
     */
    private static function assertNotEmpty(array $values, string $rule): void
    {
        if ($values === []) {
            throw new InvalidArgumentException($rule . '() needs at least one value.');
        }
    }

    /**
     * Reject an empty list, or an entry that is not a string, and return the entries without their keys.
     *
     * An entry of another type is named by its position, not by its key, so
     * nothing from the array itself reaches the message.
     *
     * @param  array<array-key, mixed>  $values Entries as declared
     * @param  string                   $rule   Rule name for the message
     * @return list<string>
     * @throws InvalidArgumentException When $values is empty
     * @throws TypeError                When an entry is not a string
     */
    private static function assertStrings(array $values, string $rule): array
    {
        self::assertNotEmpty($values, $rule);
        $position = 0;
        $list     = [];
        foreach ($values as $value) {
            if (!\is_string($value)) {
                throw new TypeError($rule . '() needs strings, got ' . get_debug_type($value) . ' at position ' . $position . '.');
            }
            $list[] = $value;
            ++$position;
        }

        return $list;
    }

    /**
     * Reject a candidate of in() / notIn() that no validated value could equal: one that is not a string, not valid UTF-8, or empty.
     *
     * A refused candidate is named by its position, not by its key, so
     * nothing from the array itself reaches the message.
     *
     * Returns the candidates without their keys.
     *
     * @param  array<array-key, mixed>  $values Candidates as declared
     * @param  string                   $rule   Rule name for the message
     * @return list<string>
     * @throws InvalidArgumentException When $values is empty, or a candidate is not valid UTF-8 or is empty
     * @throws TypeError                When a candidate is not a string
     */
    private static function assertStringCandidates(array $values, string $rule): array
    {
        self::assertNotEmpty($values, $rule);
        $position = 0;
        $list     = [];
        foreach ($values as $value) {
            if (!\is_string($value)) {
                throw new TypeError($rule . '() needs strings, got ' . get_debug_type($value) . ' at position ' . $position . '.');
            }
            if (!mb_check_encoding($value, 'UTF-8')) {
                throw new InvalidArgumentException($rule . '() needs values in valid UTF-8, got invalid UTF-8 at position ' . $position . '.');
            }
            if ($value === '') {
                throw new InvalidArgumentException($rule . '() needs values that are not empty, got an empty string at position ' . $position . '.');
            }
            $list[] = $value;
            ++$position;
        }

        return $list;
    }

    /**
     * Reject a pattern that PCRE cannot compile.
     *
     * @param  string                   $pattern PCRE pattern with delimiters
     * @return void
     * @throws InvalidArgumentException When the pattern does not compile
     */
    private static function assertPattern(string $pattern): void
    {
        set_error_handler(static function (int $errno, string $errstr) use ($pattern): never {
            throw new InvalidArgumentException('Invalid regular expression ' . $pattern . ': ' . $errstr);
        });
        try {
            $result = preg_match($pattern, '');
        } finally {
            restore_error_handler();
        }

        if ($result === false) {
            throw new InvalidArgumentException('Invalid regular expression ' . $pattern . ': ' . preg_last_error_msg());
        }
    }

    /**
     * Whether a validated value of this field can be the given value: any string of valid UTF-8.
     *
     * @internal Read by Validator to check the values of requiredIf() / when().
     *
     * @param  mixed $value Value given to requiredIf() / when()
     * @return bool
     */
    public function canHold(mixed $value): bool
    {
        return \is_string($value) && mb_check_encoding($value, 'UTF-8');
    }

    /**
     * The validated value as it is.
     *
     * @param  string $value Validated value
     * @return string
     */
    #[\Override]
    protected function output(mixed $value): mixed
    {
        return $value;
    }

    /**
     * Type of the validated value as PHP names it.
     *
     * @internal Read by ValidatedRequest.
     *
     * @return string
     */
    #[\Override]
    public function valueType(): string
    {
        return 'string';
    }
}
