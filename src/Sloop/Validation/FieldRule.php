<?php

declare(strict_types=1);

namespace Sloop\Validation;

use BackedEnum;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use TypeError;
use UnexpectedValueException;

/**
 * Rules declared on one field, starting from the type the field must have.
 *
 * Each builder method returns a modified copy, so a rule held in a shared
 * variable is never changed by a later call on it.
 *
 * Processing order for one value, by the rules declared on the field itself:
 * sanitize (only when the raw value is a valid UTF-8 string), then the
 * emptiness check (a missing key, null and '' count as empty, and a subclass
 * may add to that), then the type check, then the rules on the size of the
 * value, then what it holds, then every other declared rule. An empty value
 * fails required() or yields the declared default; a value of the wrong type
 * or the wrong size stops before what it holds is read. The rules that look
 * at other fields (requiredWith(), requiredIf(), same(), different(), the
 * other comparisons with another field and when()) are judged by Validator
 * after every field has gone through these.
 *
 * A subclass that can have a default declares default() with a native type
 * and passes the value on to withDefault().
 *
 * @template T
 *
 * @template-covariant O = mixed Type of the value values() hands out, which output() turns T into
 *
 * @phpstan-sealed ArrayRule|TemporalRule|BoolRule|DecimalRule|EnumRule|FileRule|FloatRule|IntRule|StringRule|TimeRule
 */
abstract class FieldRule
{
    /**
     * Whether an empty value is an error.
     *
     * @var bool
     */
    private bool $required = false;

    /**
     * Message given to required() with `message:`.
     *
     * @var string|null
     */
    private ?string $requiredMessage = null;

    /**
     * Flag given to required() with `flag:`.
     *
     * @var string|null
     */
    private ?string $requiredFlag = null;

    /**
     * Whether default() was called.
     *
     * @var bool
     */
    private bool $hasDefault = false;

    /**
     * Value used when the field is empty.
     *
     * @var T|null
     */
    private mixed $default = null;

    /**
     * The default as built for the last validation, with that validation's time and what the default compares by.
     *
     * Built once per validation: within one, a container's default can be
     * large and one input can leave a list element empty many times over, so
     * every empty element shares it. The next validation builds its own, so
     * an object handed out (a date) is never shared with another validation,
     * and a date follows the zone the clock reads then.
     *
     * @var array{DateTimeImmutable, mixed, mixed}|null
     */
    private ?array $builtDefault = null;

    /**
     * Message used for every rule of this field that has no message of its own.
     *
     * @var string|null
     */
    private ?string $fieldMessage = null;

    /**
     * Name shown in messages in place of the field name.
     *
     * @var string|null
     */
    private ?string $displayLabel = null;

    /**
     * Declared rules, in declaration order.
     *
     * @var list<Check<T>>
     */
    private array $checks = [];

    /**
     * Declared rules on the size of the value, which run before what it holds is read.
     *
     * @var list<Check<T>>
     */
    private array $sizeChecks = [];

    /**
     * Declared rules that read the validated elements, which run only when every element passed.
     *
     * @var list<Check<T>>
     */
    private array $elementChecks = [];

    /**
     * Rules given to using().
     *
     * @var list<Check<O>>
     */
    private array $usingChecks = [];

    /**
     * Declared rules comparing this field with another field.
     *
     * @var list<Comparison>
     */
    private array $comparisons = [];

    /**
     * How each comparison that is not a same() / different() decides, keyed by its position in $comparisons.
     *
     * Each receives this field's typed value and the other field's validated
     * value, which is null when that field was empty and had no default.
     *
     * @var array<int, Closure(T, mixed): bool>
     */
    private array $comparisonTests = [];

    /**
     * Declared requiredWith() / requiredIf() rules.
     *
     * @var list<RequiredCondition>
     */
    private array $requiredConditions = [];

    /**
     * Declared when() conditions, each paired by position with its rules in $whenChecks.
     *
     * @var list<WhenCondition>
     */
    private array $whens = [];

    /**
     * Rules each when() adds: on the size of the value, on what it holds, and on its elements.
     *
     * @var list<array{list<Check<T>>, list<Check<T>>, list<Check<T>>, list<Check<O>>}>
     */
    private array $whenChecks = [];

    /**
     * Create a rule set for one field.
     *
     * @param  list<Sanitize|Closure(string): mixed> $sanitizers Sanitizers applied before validation, in order
     * @throws InvalidArgumentException              When Sanitize::StripNewlines, StripTabs or StripControlChars follows Sanitize::StripTags
     */
    public function __construct(
        private array $sanitizers,
    ) {
        $strippedTags = false;
        foreach ($sanitizers as $sanitizer) {
            if ($sanitizer === Sanitize::StripTags) {
                $strippedTags = true;
                continue;
            }
            // strip_tags() leaves a `<` as text when the next character is
            // whitespace; deleting that character afterwards turns the text
            // back into a tag.
            if ($strippedTags && \in_array($sanitizer, [Sanitize::StripNewlines, Sanitize::StripTabs, Sanitize::StripControlChars], true)) {
                throw new InvalidArgumentException(
                    'Sanitize::' . $sanitizer->name . ' must come before Sanitize::StripTags, not after it.',
                );
            }
        }
    }

    /**
     * Fail when the field is empty: missing, null or '', or what a type adds to
     * that, such as an upload carrying UPLOAD_ERR_NO_FILE.
     *
     * @param  string|null               $message Message for this rule only
     * @param  string|null               $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return static
     * @throws LogicException            When a default has been declared, since the default would never be used, or requiredWith() / requiredIf() has, since the field would always be required
     * @throws \InvalidArgumentException When the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     */
    #[\NoDiscard('FieldRule::required() returns a new rule. The original is not modified.')]
    public function required(?string $message = null, ?string $flag = null): static
    {
        if ($this->hasDefault) {
            throw new LogicException('A field cannot be both required and have a default.');
        }
        if ($this->requiredConditions !== []) {
            throw new LogicException('A field cannot be both required and required on a condition.');
        }
        if ($message !== null) {
            ValidationMessages::assertRuleMessage('required', $message);
        }

        $copy                  = clone $this;
        $copy->required        = true;
        $copy->requiredMessage = $message;
        $copy->requiredFlag    = self::checkedFlag($flag);

        return $copy;
    }

    /**
     * Use this message for every failure of this field that has no message of its own.
     *
     * The position in the chain does not matter: the message applies to all
     * rules of the field, not to the rule written just before it. Only
     * `{label}` is filled in whichever rule fails, so it is the only
     * placeholder the message can have.
     *
     * @param  string                    $message Message template, with `{label}` as its only placeholder
     * @return static
     * @throws LogicException            When a field message has already been set
     * @throws \InvalidArgumentException When the template is malformed, contains `'{` or has a placeholder other than `{label}`
     */
    #[\NoDiscard('FieldRule::message() returns a new rule. The original is not modified.')]
    public function message(string $message): static
    {
        if ($this->fieldMessage !== null) {
            throw new LogicException('The field message has already been set.');
        }
        ValidationMessages::assertFieldMessage($message);

        $copy               = clone $this;
        $copy->fieldMessage = $message;

        return $copy;
    }

    /**
     * Name to show in messages in place of the field name.
     *
     * @param  string                   $label Display name, not empty, in valid UTF-8
     * @return static
     * @throws LogicException           When a label has already been set
     * @throws InvalidArgumentException When the label is empty or in invalid UTF-8
     */
    #[\NoDiscard('FieldRule::label() returns a new rule. The original is not modified.')]
    public function label(string $label): static
    {
        if ($this->displayLabel !== null) {
            throw new LogicException('The label has already been set.');
        }
        if ($label === '') {
            throw new InvalidArgumentException(
                'label() needs a name to show in messages, and an empty label shows none; leave label() out to show the field name, key or position.',
            );
        }
        if (!mb_check_encoding($label, 'UTF-8')) {
            throw new InvalidArgumentException('label() needs a name in valid UTF-8.');
        }

        $copy               = clone $this;
        $copy->displayLabel = $label;

        return $copy;
    }

    /**
     * Fail unless the validated value equals the validated value of another field.
     *
     * Both sides are compared after sanitizing and type conversion. The rule
     * is not evaluated when the other field failed a rule of its own; a
     * failure of the other field's own same() / different(), or of the rules
     * its when() adds, does not stop it, so the result does not depend on the
     * order of the fields.
     *
     * @param  string                    $field   Name of the other field
     * @param  string|null               $message Message for this rule only
     * @param  string|null               $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return static
     * @throws \InvalidArgumentException When the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     */
    #[\NoDiscard('FieldRule::same() returns a new rule. The original is not modified.')]
    public function same(string $field, ?string $message = null, ?string $flag = null): static
    {
        return $this->withComparison(new Comparison('same', $field, $message, flag: self::checkedFlag($flag)));
    }

    /**
     * Fail when the validated value equals the validated value of another field.
     *
     * @param  string                    $field   Name of the other field
     * @param  string|null               $message Message for this rule only
     * @param  string|null               $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return static
     * @throws \InvalidArgumentException When the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     */
    #[\NoDiscard('FieldRule::different() returns a new rule. The original is not modified.')]
    public function different(string $field, ?string $message = null, ?string $flag = null): static
    {
        return $this->withComparison(new Comparison('different', $field, $message, flag: self::checkedFlag($flag)));
    }

    /**
     * Fail when the field is empty while any of the given fields is filled.
     *
     * A field counts as filled when it is not empty or has a default, and has
     * not failed a rule of its own (a failure of its same() / different() or
     * of the rules its when() adds does not count). To require two fields together, declare
     * this on both.
     *
     * @param  string|list<string>      $fields  Name of the other field, or a list of names (keys are ignored)
     * @param  string|null              $message Message for this rule only
     * @param  string|null              $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return static
     * @throws LogicException           When the field is required
     * @throws InvalidArgumentException When $fields is an empty list, or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     * @throws TypeError                When a name in the list is not a string
     */
    #[\NoDiscard('FieldRule::requiredWith() returns a new rule. The original is not modified.')]
    public function requiredWith(string|array $fields, ?string $message = null, ?string $flag = null): static
    {
        if ($fields === []) {
            throw new InvalidArgumentException('requiredWith() needs at least one field.');
        }
        $names = [];
        foreach (\is_string($fields) ? [$fields] : $fields as $name) {
            try {
                $names[] = self::fieldName($name);
            } catch (TypeError $e) {
                // The engine's message names the private helper; say which name it was by
                // position, not by key, so nothing from the array itself reaches the message.
                throw new TypeError('requiredWith() needs strings, got ' . get_debug_type($name) . ' at position ' . \count($names) . '.', previous: $e);
            }
        }

        return $this->withRequiredCondition(new RequiredCondition('requiredWith', $names, [], $message, self::checkedFlag($flag)));
    }

    /**
     * Fail when the field is empty while another field has one of the given values.
     *
     * The other field's validated value is compared with `===`, so it has to
     * be of the type that field yields: a string for Rule::string(), an int
     * for Rule::int(), a float for Rule::float(), a bool for Rule::bool() and
     * a case for Rule::enum(). The other field is not looked at when it is
     * empty without a default or failed a rule of its own, counted the same
     * way as in requiredWith().
     *
     * @param  string                                                                  $field   Name of the other field
     * @param  string|int|float|bool|BackedEnum|list<string|int|float|bool|BackedEnum> $value   Value, or list of values (keys are ignored), that makes this field required
     * @param  string|null                                                             $message Message for this rule only
     * @param  string|null                                                             $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return static
     * @throws LogicException                                                          When the field is required
     * @throws InvalidArgumentException                                                When $value is an empty list, or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     * @throws TypeError                                                               When $value, or a value in the list, is not a string, int, float, bool or backed enum case
     */
    #[\NoDiscard('FieldRule::requiredIf() returns a new rule. The original is not modified.')]
    public function requiredIf(string $field, string|int|float|bool|BackedEnum|array $value, ?string $message = null, ?string $flag = null): static
    {
        return $this->withRequiredCondition(
            new RequiredCondition('requiredIf', [$field], self::conditionValues($value, 'requiredIf'), $message, self::checkedFlag($flag)),
        );
    }

    /**
     * Add a rule of the application's own, decided by a closure.
     *
     * The closure receives the value as values() hands it out (a decimal's
     * string or BcMath\Number, a date and time in UTC; for an array type, the
     * array of its validated elements, an empty element as its default), and
     * returns true when the value passes.
     * Pass a static or service method as a first-class callable
     * (`$users->exists(...)`). The closure does not run when the field is
     * empty or takes its default, nor while any other rule on the value
     * declared alongside it has failed, so a value that fails them never
     * reaches it. A rule on the size added by when(), maxCount() included,
     * judges a value whose elements have already been validated, so it does
     * not bound how often the elements' using() runs; bound it on the field
     * itself. The rules judged later, once every field has its value
     * (same(), different() and the other comparisons with another field, and
     * the rules when() adds), do not stop a using() declared on the field
     * itself. A using() added by when() waits for the field's own rules on
     * the value and for the other rules of the same when(), but not for the
     * rules another when() adds. Several using() do not stop one another, so
     * a using() added by when() runs whatever the field's own using()
     * returned. An exception the closure throws is not caught.
     *
     * The name is the rule's name in errors(). The language files hold only
     * the framework's rules, so give the message here or with message() on
     * this field or on a field holding it; the Validator refuses a using()
     * with neither when it is built.
     *
     * @param  string                   $name    Rule name: a letter, then letters and digits, not one of the framework's rule names in any case
     * @param  Closure(O): mixed        $test    Takes the value as values() hands it out and returns true when it passes, false when it fails; anything else is refused at validation
     * @param  string|null              $message Message for this rule only
     * @param  string|null              $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return static
     * @throws InvalidArgumentException When the name is malformed or one of the framework's rule names, or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     */
    #[\NoDiscard('FieldRule::using() returns a new rule. The original is not modified.')]
    public function using(string $name, Closure $test, ?string $message = null, ?string $flag = null): static
    {
        if (preg_match('/\A[A-Za-z][A-Za-z0-9]*\z/', $name) !== 1) {
            throw new InvalidArgumentException(
                'using() needs a rule name made of a letter followed by letters and digits, got "' . $name . '".',
            );
        }
        if (ValidationMessages::isFrameworkRule($name)) {
            throw new InvalidArgumentException(
                'using() cannot take the name "' . $name . '", which a rule of the framework uses; give the rule a name of its own.',
            );
        }

        if ($message !== null) {
            ValidationMessages::assertRuleMessage($name, $message);
        }
        $flag = self::checkedFlag($flag);

        $copy                = clone $this;
        $copy->usingChecks[] = new Check(
            $name,
            [],
            /** @param O $value */
            static function (mixed $value) use ($name, $test): bool {
                $result = $test($value);
                if (!\is_bool($result)) {
                    throw new UnexpectedValueException(
                        'The closure given to using("' . $name . '") must return a bool, got ' . get_debug_type($result) . '.',
                    );
                }

                return $result;
            },
            $message,
            flag: $flag,
        );

        return $copy;
    }

    /**
     * Apply more rules while another field has one of the given values.
     *
     * The closure receives this rule with no rules of its own and returns it
     * with the rules to add. It runs once, here, must add at least one rule and
     * may only add rules on the value: required(), default(), label(),
     * message(), same(), different() and the other comparisons with another
     * field, requiredWith(), requiredIf() and when() are refused. The added
     * rules run after the field's own, and like those, not when the field is
     * empty. A rule on the size of the value added here stops only the other
     * rules added by the same when().
     *
     * The other field is compared as in requiredIf(). A failure added by
     * another field's when() does not stop the comparison.
     *
     * @param  string                                                                  $field Name of the other field
     * @param  string|int|float|bool|BackedEnum|list<string|int|float|bool|BackedEnum> $value Value, or list of values (keys are ignored), that makes the rules apply
     * @param  Closure(static): mixed                                                  $then  Adds the rules to the rule it receives and returns it
     * @return static
     * @throws InvalidArgumentException                                                When $value is an empty list, or the closure adds no rules or does anything other than add rules
     * @throws TypeError                                                               When $value, or a value in the list, is not a string, int, float, bool or backed enum case
     */
    #[\NoDiscard('FieldRule::when() returns a new rule. The original is not modified.')]
    public function when(string $field, string|int|float|bool|BackedEnum|array $value, Closure $then): static
    {
        $values = self::conditionValues($value, 'when');
        $probe  = $this->withoutRules()->withoutRuleMarks();
        $added  = $then($probe);
        if (!$added instanceof static || $added::class !== static::class) {
            throw new InvalidArgumentException('when() needs the closure to return the rule it was given, with rules added.');
        }
        if ((array) $added->withoutChecks()->withoutRuleMarks() !== (array) $probe) {
            throw new InvalidArgumentException('when() can only add rules on the value; the closure changed something else about the field.');
        }
        if ($added->sizeChecks === [] && $added->checks === [] && $added->elementChecks === [] && $added->usingChecks === []) {
            throw new InvalidArgumentException('when() needs the closure to add at least one rule.');
        }

        $copy               = clone $this;
        $copy->whens[]      = new WhenCondition($field, $values);
        $copy->whenChecks[] = [$added->sizeChecks, $added->checks, $added->elementChecks, $added->usingChecks];

        return $copy;
    }

    /**
     * Validate one raw value.
     *
     * @internal Called by Validator, by ListRule for each of its elements and for an empty
     *           element of its default, and by ShapeRule when its default says nothing for a key.
     *
     * @param  mixed                    $raw Raw input value; null when the key is missing
     * @param  DateTimeImmutable        $now Time of the validation, read once from the Validator's clock
     * @return FieldOutcome
     * @throws UnexpectedValueException When a sanitizer closure or a closure given to using() returns the wrong type
     * @throws RuntimeException         When PCRE aborts while a Sanitize case is running, a file's stream cannot be read, or ICU cannot split a string into grapheme clusters or count them
     * @throws InvalidArgumentException When Rule::date()'s format cannot read back a limit, a default or today's date in the time zone of the validation
     */
    public function evaluate(mixed $raw, DateTimeImmutable $now): FieldOutcome
    {
        $value = $raw;
        if (\is_string($value) && mb_check_encoding($value, 'UTF-8')) {
            $value = $this->sanitize($value);
        }

        if ($this->isEmpty($value)) {
            return $this->emptyOutcome($now);
        }

        $typed = $this->coerce($value);
        if (!$typed instanceof TypeMismatch) {
            $typed = $this->inFrame($typed, $now);
        }
        if ($typed instanceof TypeMismatch) {
            $rule   = $typed->rule ?? $this->typeRule();
            $params = $typed->rule === null ? $this->typeParams() : $typed->params;

            return new FieldOutcome(null, null, [new Failure($rule, $params)]);
        }

        // A value of the wrong size stops here, the way one of the wrong type does.
        $failures = $this->run($this->sizeChecks, $typed, $now);
        if ($failures !== []) {
            return new FieldOutcome(null, null, $failures);
        }

        $sized = $typed;

        [$failures, $typed, $comparable, $elements] = $this->validateChildren($typed, $now);
        $checked      = $this->run($this->checks, $typed, $now);
        $lengthFailed = self::failedLength($checked);
        $own          = [
            ...$failures,
            ...$checked,
            ...($failures === [] ? $this->run($this->elementChecks, $elements, $now) : []),
        ];
        $ownPassed    = $own === [];
        // The rules given to using() read the value as values() hands it out,
        // not the type's working form (a decimal's DecimalLiteral, a date and
        // time before it is moved to UTC).
        $output = $this->output($typed);

        return new FieldOutcome(
            $output,
            $comparable,
            $ownPassed ? $this->run($this->usingChecks, $output, $now) : $own,
            // The Validator knows which when() applies only once every field
            // has its value, so it runs them through this, with the typed
            // value kept here; a when() that does not apply never runs.
            runWhen: fn (int $index): array => $this->runWhen($index, $sized, $typed, $elements, $failures === [], $ownPassed, $output, $now),
            compare: fn (int $index, FieldOutcome $other): bool => $this->holds($index, $sized, $comparable, $other, $lengthFailed),
        );
    }

    /**
     * What an empty value gives: the required failure, null, or the default.
     *
     * @param  DateTimeImmutable        $now Time of the validation
     * @return FieldOutcome
     * @throws InvalidArgumentException When a date default cannot be read back as a date in the time zone of the validation
     */
    private function emptyOutcome(DateTimeImmutable $now): FieldOutcome
    {
        if ($this->required) {
            return new FieldOutcome(null, null, [new Failure('required', [], $this->requiredMessage, flag: $this->requiredFlag)]);
        }

        if ($this->default === null) {
            return new FieldOutcome(null, null, [], empty: true);
        }

        // The Validator hands every rule of one validation the same time
        // object, and a different one to each validation.
        if ($this->builtDefault === null || $this->builtDefault[0] !== $now) {
            $this->builtDefault = [
                $now,
                $this->outputOfDefault($this->default, $now),
                $this->comparableOfDefault($this->default, $now),
            ];
        }

        return new FieldOutcome($this->builtDefault[1], $this->builtDefault[2], [], empty: true);
    }

    /**
     * Run the rules one when() adds.
     *
     * @param  int                      $index          Position of the when() among those declared
     * @param  T                        $sized          Value the rules on the size test, before what it holds was read
     * @param  T                        $typed          Value the other rules test
     * @param  T                        $elements       Value the rules reading the elements test
     * @param  bool                     $elementsPassed Whether every element passed, without which those rules do not run
     * @param  bool                     $ownPassed      Whether every rule declared on the field itself passed, without which the using() rules added here do not run
     * @param  O                        $output         Value as values() hands it out, which the using() rules added here read
     * @param  DateTimeImmutable        $now            Time of the validation
     * @return list<Failure>
     * @throws RuntimeException         When a file's stream cannot be read, or ICU cannot split a string into grapheme clusters or count them
     * @throws InvalidArgumentException When Rule::date()'s format cannot read back a limit, a default or today's date in the time zone of the validation
     * @throws UnexpectedValueException When a closure given to using() returns something other than a bool
     */
    private function runWhen(int $index, mixed $sized, mixed $typed, mixed $elements, bool $elementsPassed, bool $ownPassed, mixed $output, DateTimeImmutable $now): array
    {
        [$sizeChecks, $checks, $elementChecks, $usingChecks] = $this->whenChecks[$index];
        $sizeFailures = $this->run($sizeChecks, $sized, $now);
        if ($sizeFailures !== []) {
            return $sizeFailures;
        }

        $failures = [
            ...$this->run($checks, $typed, $now),
            ...($elementsPassed ? $this->run($elementChecks, $elements, $now) : []),
        ];

        return $failures === [] && $ownPassed ? $this->run($usingChecks, $output, $now) : $failures;
    }

    /**
     * Run a set of rules over a value, keeping every failure.
     *
     * @template V
     * @param  list<Check<V>>           $checks Rules to run
     * @param  V                        $typed  Value the rules test
     * @param  DateTimeImmutable        $now    Time of the validation
     * @return list<Failure>
     * @throws RuntimeException         When a file's stream cannot be read, or ICU cannot split a string into grapheme clusters or count them
     * @throws InvalidArgumentException When Rule::date()'s format cannot read back a limit, a default or today's date in the time zone of the validation
     * @throws UnexpectedValueException When a closure given to using() returns something other than a bool
     */
    private function run(array $checks, mixed $typed, DateTimeImmutable $now): array
    {
        $failures = [];
        foreach ($checks as $check) {
            if (!($check->passes)($typed, $now)) {
                $params     = $check->paramsAt === null ? $check->params : ($check->paramsAt)($now);
                $failures[] = new Failure($check->rule, $params, $check->message, flag: $check->flag);
            }
        }

        return $failures;
    }

    /**
     * The label set with label(), if any.
     *
     * @internal Read by Validator and ShapeRule when building messages.
     *
     * @return string|null
     */
    public function displayLabel(): ?string
    {
        return $this->displayLabel;
    }

    /**
     * The name of a rule given to using() on this field or inside it that has no message, if any.
     *
     * A rule given to using() has no entry in the language files, so it needs
     * `message:` or the message() of its field or of a field holding it.
     *
     * @internal Read by Validator when it is built.
     *
     * @return string|null
     */
    public function usingWithoutMessage(): ?string
    {
        if ($this->fieldMessage !== null) {
            return null;
        }
        $usingChecks = $this->usingChecks;
        foreach ($this->whenChecks as [, , , $whenUsingChecks]) {
            $usingChecks = [...$usingChecks, ...$whenUsingChecks];
        }
        foreach ($usingChecks as $check) {
            if ($check->message === null) {
                return $check->rule;
            }
        }

        return $this->childUsingWithoutMessage();
    }

    /**
     * The name of a rule given to using() inside what this field holds that has no message of its own, if any.
     *
     * @return string|null
     */
    protected function childUsingWithoutMessage(): ?string
    {
        return null;
    }

    /**
     * Names of the flags the rules of this field declare, the rules inside what it holds included.
     *
     * @internal Read by Validator, which refuses a flag no rule declares.
     *
     * @return list<string>
     */
    public function declaredFlags(): array
    {
        $declared = [$this->requiredFlag];
        foreach ([$this->sizeChecks, $this->checks, $this->elementChecks, $this->usingChecks, ...array_merge(...$this->whenChecks)] as $checks) {
            foreach ($checks as $check) {
                $declared[] = $check->flag;
            }
        }
        foreach ([...$this->comparisons, ...$this->requiredConditions] as $rule) {
            $declared[] = $rule->flag;
        }

        $flags = $this->childFlags();
        foreach ($declared as $flag) {
            if ($flag !== null) {
                $flags[] = $flag;
            }
        }

        return $flags;
    }

    /**
     * Names of the flags the rules inside what this field holds declare.
     *
     * @return list<string>
     */
    protected function childFlags(): array
    {
        return [];
    }

    /**
     * The message set with message(), if any.
     *
     * @internal Read by Validator and by the array rules when building messages.
     *
     * @return string|null
     */
    public function fieldMessage(): ?string
    {
        return $this->fieldMessage;
    }

    /**
     * Whether same() / different() can say anything about this field.
     *
     * A type whose validated value is an object that no two inputs can share
     * answers false, so that a comparison naming it, or declared on it, is
     * refused when it is declared rather than reporting the same verdict for
     * every input.
     *
     * @internal Read by Validator for both sides of a declared comparison.
     *
     * @return bool
     */
    public function comparesByValue(): bool
    {
        return true;
    }

    /**
     * Prepare a value a container declares as the default of this field.
     *
     * The value goes through what default() does with it and is refused
     * where default() would refuse it, with the types checked strictly
     * whatever the caller's strict_types. A type without default() refuses
     * every value.
     *
     * @param  mixed                    $value Value the container's default holds for this field, not empty
     * @return mixed
     * @throws InvalidArgumentException When default() would refuse the value
     */
    protected function prepareDefault(mixed $value): mixed
    {
        throw new InvalidArgumentException($this->typeRule() . '() has no default.');
    }

    /**
     * The exception for a default of the wrong type.
     *
     * @param  string                   $expected What default() takes, with its article
     * @param  mixed                    $value    Value given
     * @return InvalidArgumentException
     */
    protected static function refusedDefault(string $expected, mixed $value): InvalidArgumentException
    {
        return new InvalidArgumentException('default() needs ' . $expected . ', got ' . get_debug_type($value) . '.');
    }

    /**
     * Turn the default this field holds into the value handed to the caller.
     *
     * @param  mixed                    $default Default as declared or prepared
     * @param  DateTimeImmutable        $now     Time of the validation
     * @return mixed
     * @throws InvalidArgumentException When a date default cannot be read back as a date in the time zone of the validation
     */
    protected function outputOfDefault(mixed $default, DateTimeImmutable $now): mixed
    {
        return $this->output($default);
    }

    /**
     * Turn the default this field holds into the value same() / different() compare with `===`.
     *
     * @param  mixed                    $default Default as declared or prepared
     * @param  DateTimeImmutable        $now     Time of the validation
     * @return mixed
     * @throws InvalidArgumentException When a date default cannot be read back as a date in the time zone of the validation
     */
    protected function comparableOfDefault(mixed $default, DateTimeImmutable $now): mixed
    {
        return $this->comparable($default);
    }

    /**
     * Declared rules comparing this field with another field.
     *
     * @internal Read by Validator, which evaluates them once every field has its value, and by ListRule, which refuses them.
     *
     * @return list<Comparison>
     */
    public function comparisons(): array
    {
        return $this->comparisons;
    }

    /**
     * The declared requiredWith() / requiredIf() rules.
     *
     * @internal Read by Validator, which evaluates them once every field has its value, and by ListRule, which refuses them.
     *
     * @return list<RequiredCondition>
     */
    public function requiredConditions(): array
    {
        return $this->requiredConditions;
    }

    /**
     * The declared when() conditions, in the order their failures appear in an outcome.
     *
     * @internal Read by Validator, which decides which of them apply, and by ListRule, which refuses them.
     *
     * @return list<WhenCondition>
     */
    public function whens(): array
    {
        return $this->whens;
    }

    /**
     * Whether default() was declared.
     *
     * @internal Read by Validator, which refuses two fields with a default required on each other.
     *
     * @return bool
     */
    public function declaresDefault(): bool
    {
        return $this->hasDefault;
    }

    /**
     * Whether required() was declared, so that an empty value fails.
     *
     * Read by ListRule and ShapeRule, which refuse a default leaving a
     * required element or key empty.
     *
     * @return bool
     */
    protected function isRequired(): bool
    {
        return $this->required;
    }

    /**
     * Whether a raw input value counts as empty for this field, judged as evaluate() judges it: after the string sanitizers.
     *
     * The sanitizers run here and again when the value is validated, so a
     * sanitizer closure is called twice for the same value.
     *
     * @internal Read by ValidatedRequest, which takes an empty value as not sent when the same field arrives in two places.
     *
     * @param  mixed                    $raw Raw input value
     * @return bool
     * @throws UnexpectedValueException When a sanitizer closure returns something other than a string
     * @throws RuntimeException         When PCRE aborts while a Sanitize case is running
     */
    public function isEmptyInput(mixed $raw): bool
    {
        $value = $raw;
        if (\is_string($value) && mb_check_encoding($value, 'UTF-8')) {
            $value = $this->sanitize($value);
        }

        return $this->isEmpty($value);
    }

    /**
     * Rules of what this field holds at a key: the element of a list, or a key of a shape.
     *
     * @internal Read by ValidatedRequest, which merges the body and the uploaded files key by key.
     *
     * @param  int|string                      $key Key inside the value
     * @return FieldRule<covariant mixed>|null Null when this field declares no rules for what it holds there, or when an array sanitizer closure can reshape the value first
     */
    public function childRule(int|string $key): ?FieldRule
    {
        return null;
    }

    /**
     * Whether a key can be left out when the body and the uploaded files are merged: one a shape does not declare, unless an array sanitizer closure can rename the keys first.
     *
     * @internal Read by ValidatedRequest, which does not merge from the uploaded files a key the rules drop.
     *
     * @param  int|string $key Key inside the value
     * @return bool
     */
    public function dropsKey(int|string $key): bool
    {
        return false;
    }

    /**
     * Whether the validated value can be null: the field is neither required() nor given a default().
     *
     * @internal Read by ValidatedRequest, whose property for such a field must accept null.
     *
     * @return bool
     */
    public function canBeNull(): bool
    {
        return !$this->required && !$this->hasDefault;
    }

    /**
     * Type of the validated value as PHP names it: a builtin type, or a class or interface name.
     *
     * @internal Read by ValidatedRequest, which checks it against the type of the property receiving the value.
     *
     * @return string
     */
    abstract public function valueType(): string;

    /**
     * Where an error of this field can be reported, the field itself first.
     *
     * Each path lists the steps from the field down to a value that can fail:
     * the key of a shape as declared, or null for an element of a list,
     * whatever its position. The field itself is the empty path.
     *
     * @internal Read by Validator, which refuses two declarations whose errors would share a key.
     *
     * @return non-empty-list<list<string|null>>
     */
    public function errorPaths(): array
    {
        return [[], ...$this->childErrorPaths()];
    }

    /**
     * Where an error of a value inside this field can be reported, as errorPaths() describes it.
     *
     * @return list<list<string|null>>
     */
    protected function childErrorPaths(): array
    {
        return [];
    }

    /**
     * Path to the first list() in this field, the field itself included, that declares no upper bound on its count.
     *
     * The path is relative to the field: '' for the field itself, `*` for
     * the elements of a list, and the key for a key of a shape, joined by
     * dots (`*.tags`). maxCount(), exactCount() and betweenCount() bound the
     * count; one added by when() does not, as it runs only on a condition.
     *
     * @internal Read by Validator and ValidatedRequest, which need every list bounded so that an input failing every element cannot exhaust memory.
     *
     * @return string|null Path, or null when every list is bounded
     */
    public function unboundedList(): ?string
    {
        return $this->childUnboundedList();
    }

    /**
     * Path to the first unbounded list() inside what this field holds, as unboundedList() describes it.
     *
     * @return string|null
     */
    protected function childUnboundedList(): ?string
    {
        return null;
    }

    /**
     * Whether maxCount(), exactCount() or betweenCount() was declared on the field itself.
     *
     * @return bool
     */
    protected function boundsCount(): bool
    {
        foreach ($this->sizeChecks as $check) {
            if ($check->rule === 'maxCount' || $check->rule === 'exactCount' || $check->rule === 'betweenCount') {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a validated value of this field can be the given value.
     *
     * Only the types whose validated value is compared as it is answer yes;
     * the others are never named by requiredIf() / when().
     *
     * @internal Read by Validator to check the values of requiredIf() / when() against the field they name.
     *
     * @param  mixed $value Value given to requiredIf() / when()
     * @return bool
     */
    public function canHold(mixed $value): bool
    {
        return false;
    }

    /**
     * Whether the value counts as nothing having been submitted.
     *
     * A missing key reaches evaluate() as null, and a form submits a field the
     * visitor left alone as ''. A subclass widens this where its own transport
     * has another way of saying the same thing.
     *
     * @param  mixed $value Raw input after sanitizing, or a declared default as it is
     * @return bool
     */
    protected function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '';
    }

    /**
     * Validate what the value holds, for a type that holds other values.
     *
     * Runs after the type check and after the rules on the size of the value,
     * and before every other rule declared on this field. A type that holds
     * nothing answers with no failures and the value unchanged.
     *
     * The third value is what same() / different() compare, built from what
     * each element compares by where the type holds elements, so that a date
     * nested in a list is compared by the instant it names. The fourth is what
     * the rules reading the elements receive.
     *
     * @param  T                                 $typed Value of the declared type
     * @param  DateTimeImmutable                 $now   Time of the validation, handed on to the elements
     * @return array{list<Failure>, T, mixed, T} Failures of the elements, the value to carry on with, the value same() / different() compare, and the value the rules reading the elements receive
     */
    protected function validateChildren(mixed $typed, DateTimeImmutable $now): array
    {
        return [[], $typed, $this->comparable($typed), $typed];
    }

    /**
     * Convert a non-empty raw value to the declared type.
     *
     * @param  mixed          $value Raw value that isEmpty() does not count as empty
     * @return T|TypeMismatch
     */
    abstract protected function coerce(mixed $value): mixed;

    /**
     * Bring a value of the declared type into the frame of the validation.
     *
     * Runs right after coerce(). A type whose value does not depend on where
     * the clock reads hands it back unchanged; one that cannot exist in that
     * frame is a type failure.
     *
     * @param  T                 $typed Value coerce() produced
     * @param  DateTimeImmutable $now   Time of the validation
     * @return T|TypeMismatch
     */
    protected function inFrame(mixed $typed, DateTimeImmutable $now): mixed
    {
        return $typed;
    }

    /**
     * Rule name reported when the value does not have the declared type.
     *
     * @return string
     */
    abstract protected function typeRule(): string;

    /**
     * Parameters reported with the type failure.
     *
     * @return array<string, int|float|string|list<int|float|string>>
     */
    protected function typeParams(): array
    {
        return [];
    }

    /**
     * Turn a validated value into the value handed to the caller.
     *
     * @param  T $value Validated value
     * @return O
     */
    abstract protected function output(mixed $value): mixed;

    /**
     * Turn a validated value into the value same() / different() compare with `===`.
     *
     * @param  T     $value Validated value
     * @return mixed
     */
    protected function comparable(mixed $value): mixed
    {
        return $value;
    }

    /**
     * Store the default after the subclass has prepared it.
     *
     * @param  T              $value Default value
     * @return static
     * @throws LogicException When the field is required or a default has already been declared
     */
    protected function withDefault(mixed $value): static
    {
        if ($this->required) {
            throw new LogicException('A field cannot be both required and have a default.');
        }
        if ($this->hasDefault) {
            throw new LogicException('The default has already been set.');
        }

        $copy             = clone $this;
        $copy->hasDefault = true;
        $copy->default    = $value;

        return $copy;
    }

    /**
     * Append a rule.
     *
     * @param  string                                                                                    $rule     Rule name; for a rule of the framework, also the language file key
     * @param  array<string, int|float|string|list<int|float|string>>                                    $params   Parameters keyed by placeholder name
     * @param  Closure(T, DateTimeImmutable): bool                                                       $passes   Returns true when the value satisfies the rule, given the time of the validation
     * @param  string|null                                                                               $message  Message for this rule only
     * @param  (Closure(DateTimeImmutable): array<string, int|float|string|list<int|float|string>>)|null $paramsAt Builds the parameters from the time of the validation, in place of $params
     * @param  string|null                                                                               $flag     Flag the result raises when this rule fails
     * @return static
     * @throws \InvalidArgumentException                                                                 When the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     */
    protected function withCheck(string $rule, array $params, Closure $passes, ?string $message, ?Closure $paramsAt = null, ?string $flag = null): static
    {
        if ($message !== null) {
            ValidationMessages::assertRuleMessage($rule, $message);
        }

        $copy           = clone $this;
        $copy->checks[] = new Check($rule, $params, $passes, $message, $paramsAt, self::checkedFlag($flag));

        return $copy;
    }

    /**
     * Append a rule that reads the validated elements, which runs only when every element passed.
     *
     * An element that failed has no validated value to read, so judging the
     * array on it would report a failure no input caused.
     *
     * @param  string                              $rule    Rule name, also the language file key
     * @param  Closure(T, DateTimeImmutable): bool $passes  Returns true when the elements, as validateChildren() hands them to these rules, satisfy the rule, given the time of the validation
     * @param  string|null                         $message Message for this rule only
     * @param  string|null                         $flag    Flag the result raises when this rule fails
     * @return static
     * @throws \InvalidArgumentException           When the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     */
    protected function withElementsCheck(string $rule, Closure $passes, ?string $message, ?string $flag = null): static
    {
        if ($message !== null) {
            ValidationMessages::assertRuleMessage($rule, $message);
        }

        $copy                  = clone $this;
        $copy->elementChecks[] = new Check($rule, [], $passes, $message, flag: self::checkedFlag($flag));

        return $copy;
    }

    /**
     * Append a rule on the size of the value, which runs before what it holds is read.
     *
     * A failure here ends the field: the value is not handed to the caller and
     * the comparisons with another field do not run. Use it only where reading
     * what the value holds is pointless once the rule has failed; anything else
     * belongs in withCheck().
     *
     * @param  string                                                 $rule    Rule name, also the language file key
     * @param  array<string, int|float|string|list<int|float|string>> $params  Parameters keyed by placeholder name
     * @param  Closure(T, DateTimeImmutable): bool                    $passes  Returns true when the value satisfies the rule, given the time of the validation
     * @param  string|null                                            $message Message for this rule only
     * @param  string|null                                            $flag    Flag the result raises when this rule fails
     * @return static
     * @throws \InvalidArgumentException                              When the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     */
    protected function withSizeCheck(string $rule, array $params, Closure $passes, ?string $message, ?string $flag = null): static
    {
        if ($message !== null) {
            ValidationMessages::assertRuleMessage($rule, $message);
        }

        $copy               = clone $this;
        $copy->sizeChecks[] = new Check($rule, $params, $passes, $message, flag: self::checkedFlag($flag));

        return $copy;
    }

    /**
     * Append a requiredWith() / requiredIf() rule.
     *
     * @param  RequiredCondition        $condition Rule to append
     * @return static
     * @throws LogicException           When the field is required
     * @throws InvalidArgumentException When the message template is malformed or has a placeholder the rule does not fill in
     */
    private function withRequiredCondition(RequiredCondition $condition): static
    {
        if ($this->required) {
            throw new LogicException('A field cannot be both required and required on a condition.');
        }
        if ($condition->message !== null) {
            ValidationMessages::assertRuleMessage($condition->rule, $condition->message);
        }

        $copy = clone $this;
        $copy->requiredConditions[] = $condition;

        return $copy;
    }

    /**
     * Read the value, or list of values, given to requiredIf() / when().
     *
     * The list's keys are ignored; a value in it of another type is named by
     * its position, not by its key, so nothing from the array itself reaches
     * the message.
     *
     * @param  string|int|float|bool|BackedEnum|array<array-key, mixed> $value  Value as the caller gave it; a list is checked here, as its type does not reach the elements
     * @param  string                                                   $method Method name, for the message
     * @return non-empty-list<string|int|float|bool|BackedEnum>
     * @throws InvalidArgumentException                                 When $value is an empty list
     * @throws TypeError                                                When a value in the list is not a string, int, float, bool or backed enum case
     */
    private static function conditionValues(string|int|float|bool|BackedEnum|array $value, string $method): array
    {
        $values = \is_array($value) ? $value : [$value];
        if ($values === []) {
            throw new InvalidArgumentException($method . '() needs at least one value.');
        }
        $checked = [];
        foreach ($values as $one) {
            if (!\is_string($one) && !\is_int($one) && !\is_float($one) && !\is_bool($one) && !$one instanceof BackedEnum) {
                throw new TypeError(
                    $method . '() compares with a string, int, float, bool or backed enum case, got ' . get_debug_type($one) . ' at position ' . \count($checked) . '.',
                );
            }
            $checked[] = $one;
        }

        return $checked;
    }

    /**
     * Take a name given to requiredWith(), letting its string type refuse anything else.
     *
     * The string parameter turns a name of any other type, null included,
     * into a TypeError, which requiredWith() catches and throws again with
     * the position of the name.
     *
     * @param  string $name Name of another field
     * @return string
     */
    private static function fieldName(string $name): string
    {
        return $name;
    }

    /**
     * Check a flag name given with `flag:`.
     *
     * @param  string|null              $flag Flag name, or null when none was given
     * @return string|null
     * @throws InvalidArgumentException When the name is not a letter followed by letters and digits
     */
    private static function checkedFlag(?string $flag): ?string
    {
        if ($flag !== null && preg_match('/\A[A-Za-z][A-Za-z0-9]*\z/', $flag) !== 1) {
            throw new InvalidArgumentException(
                'A flag needs a name made of a letter followed by letters and digits, got "' . $flag . '".',
            );
        }

        return $flag;
    }

    /**
     * This rule with nothing declared on it beyond its type, for a when() closure to add to.
     *
     * @return static
     */
    private function withoutRules(): static
    {
        $copy                  = $this->withoutChecks();
        $copy->required        = false;
        $copy->requiredMessage = null;
        $copy->requiredFlag    = null;
        $copy->hasDefault      = false;
        $copy->default         = null;
        $copy->fieldMessage    = null;
        $copy->displayLabel    = null;
        $copy->comparisons     = [];
        $copy->comparisonTests = [];
        $copy->requiredConditions = [];
        $copy->whens              = [];
        $copy->whenChecks         = [];

        return $copy;
    }

    /**
     * This rule without the rules on its value.
     *
     * @return static
     */
    private function withoutChecks(): static
    {
        $copy                = clone $this;
        $copy->checks        = [];
        $copy->sizeChecks    = [];
        $copy->elementChecks = [];
        $copy->usingChecks   = [];

        return $copy;
    }

    /**
     * This rule without the marks a type keeps about which of its rules were added.
     *
     * when() gives its closure a rule without rules or marks, so the rules the
     * closure adds bring everything they need with them, and compares what
     * the closure returns with it, leaving out the rules. A mark set while
     * adding a rule is part of adding it, not a change to the field, so it is
     * left out as well.
     *
     * @return static
     */
    protected function withoutRuleMarks(): static
    {
        return $this;
    }

    /**
     * Append a rule that compares with another field and decides with the given test.
     *
     * @param  string                    $rule    Rule name, also the language file key and the declaring method's name
     * @param  string                    $field   Name of the other field
     * @param  string|null               $message Message for this rule only
     * @param  Closure(T, mixed): bool   $test    Whether this field's typed value passes against the other field's validated value (null when that one was empty without a default)
     * @param  bool                      $bounded Whether the field must bound its length in code points or bytes (see Comparison)
     * @param  string|null               $flag    Flag the result raises when this rule fails
     * @return static
     * @throws \InvalidArgumentException When the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     */
    protected function withFieldComparison(string $rule, string $field, ?string $message, Closure $test, bool $bounded = false, ?string $flag = null): static
    {
        $copy = $this->withComparison(new Comparison($rule, $field, $message, static::class, $this->typeRule(), $bounded, self::checkedFlag($flag)));

        $copy->comparisonTests[\count($copy->comparisons) - 1] = $test;

        return $copy;
    }

    /**
     * Whether the comparison at the given position holds against the other field.
     *
     * @param  int          $index        Position of the comparison
     * @param  T            $typed        This field's typed value
     * @param  mixed        $comparable   This field's comparable value
     * @param  FieldOutcome $other        Outcome of the other field
     * @param  bool         $lengthFailed Whether the field failed maxLength() or exactLength()
     * @return bool
     */
    private function holds(int $index, mixed $typed, mixed $comparable, FieldOutcome $other, bool $lengthFailed): bool
    {
        // A value already refused for its length is not searched: the bound is what keeps the search short.
        if ($lengthFailed && $this->comparisons[$index]->bounded) {
            return true;
        }

        $test = $this->comparisonTests[$index] ?? null;

        return $test === null
            ? $this->comparisons[$index]->passes($comparable, $other->comparable)
            : $test($typed, $other->value);
    }

    /**
     * Whether the failures include a rule on the length of the value.
     *
     * @param  list<Failure> $failures Failures of the declared rules
     * @return bool
     */
    private static function failedLength(array $failures): bool
    {
        foreach ($failures as $failure) {
            if ($failure->rule === 'maxLength' || $failure->rule === 'exactLength') {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the field declares maxLength() or exactLength() counted in code points or bytes.
     *
     * A length in grapheme clusters bounds nothing: one cluster can hold any
     * number of code points (a letter followed by zero width joiners).
     *
     * @internal Read by Validator for the comparisons that need a bound on the length.
     *
     * @return bool
     */
    public function boundsLength(): bool
    {
        foreach ($this->checks as $check) {
            $unit = $check->params['unit'] ?? null;
            if (($check->rule === 'maxLength' || $check->rule === 'exactLength')
                && ($unit === LengthUnit::Codepoints->value || $unit === LengthUnit::Bytes->value)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Append a rule comparing with another field.
     *
     * @param  Comparison                $comparison Rule to append
     * @return static
     * @throws \InvalidArgumentException When the message template is malformed or has a placeholder the rule does not fill in
     */
    private function withComparison(Comparison $comparison): static
    {
        if ($comparison->message !== null) {
            ValidationMessages::assertRuleMessage($comparison->rule, $comparison->message);
        }

        $copy                = clone $this;
        $copy->comparisons[] = $comparison;

        return $copy;
    }

    /**
     * Run the sanitizers in order.
     *
     * @param  string                   $value Valid UTF-8 input
     * @return string
     * @throws UnexpectedValueException When a closure returns something other than a string
     * @throws RuntimeException         When PCRE aborts while a Sanitize case is running
     */
    private function sanitize(string $value): string
    {
        foreach ($this->sanitizers as $sanitizer) {
            if ($sanitizer instanceof Sanitize) {
                $value = $sanitizer->apply($value);
                continue;
            }

            $result = $sanitizer($value);
            if (!\is_string($result)) {
                throw new UnexpectedValueException(
                    'A sanitizer closure must return a string, got ' . get_debug_type($result) . '.',
                );
            }
            $value = $result;
        }

        return $value;
    }
}
