<?php

declare(strict_types=1);

namespace Sloop\Validation;

use InvalidArgumentException;
use TypeError;

/**
 * Rules for a field whose validated value is a float.
 *
 * Accepts a JSON int or float and a string of the form `-?\d+(\.\d+)?`; an
 * int becomes a float. `".5"`, `"1."`, an exponent, NAN, and INF are type
 * failures.
 *
 * @extends FieldRule<float, float>
 */
final class FloatRule extends FieldRule
{
    /**
     * Use this value when the field is empty.
     *
     * The default is returned as is; the declared rules are not applied to it.
     *
     * @param  float                    $value Value to use for an empty field
     * @return self
     * @throws InvalidArgumentException When the value is NAN, INF or -INF
     * @throws \LogicException          When the field is required or a default has already been declared
     */
    #[\NoDiscard('FloatRule::default() returns a new rule. The original is not modified.')]
    public function default(float $value): self
    {
        return $this->withDefault(self::checkedDefault($value));
    }

    /**
     * Prepare a value a container declares as the default of this field.
     *
     * @param  mixed                    $value Value the container's default holds for this field, not empty
     * @return mixed
     * @throws InvalidArgumentException When the value is not a float or an int, or is NAN, INF or -INF
     */
    protected function prepareDefault(mixed $value): mixed
    {
        // default() takes an int as well, the way a float parameter does.
        if (!\is_float($value) && !\is_int($value)) {
            throw self::refusedDefault('a float or an int', $value);
        }

        return self::checkedDefault((float) $value);
    }

    /**
     * Refuse a default that is not finite, which no input can give the field.
     *
     * @param  float                    $value Default as declared
     * @return float
     * @throws InvalidArgumentException When the default is NAN, INF or -INF
     */
    private static function checkedDefault(float $value): float
    {
        if (!is_finite($value)) {
            throw new InvalidArgumentException('The default of float() must be a finite number, got ' . var_export($value, true) . '.');
        }

        return $value;
    }

    /**
     * Fail when the value is less than given.
     *
     * @param  int|float                $min     Smallest accepted value
     * @param  string|null              $message Message for this rule only
     * @param  string|null              $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return self
     * @throws InvalidArgumentException When $min is not finite, or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     */
    #[\NoDiscard('FloatRule::min() returns a new rule. The original is not modified.')]
    public function min(int|float $min, ?string $message = null, ?string $flag = null): self
    {
        $bound = self::bound($min);

        return $this->withCheck('min', ['min' => $min], static fn (float $value): bool => $value >= $bound, $message, flag: $flag);
    }

    /**
     * Fail when the value is greater than given.
     *
     * @param  int|float                $max     Largest accepted value
     * @param  string|null              $message Message for this rule only
     * @param  string|null              $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return self
     * @throws InvalidArgumentException When $max is not finite, or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     */
    #[\NoDiscard('FloatRule::max() returns a new rule. The original is not modified.')]
    public function max(int|float $max, ?string $message = null, ?string $flag = null): self
    {
        $bound = self::bound($max);

        return $this->withCheck('max', ['max' => $max], static fn (float $value): bool => $value <= $bound, $message, flag: $flag);
    }

    /**
     * Fail unless the value is between the two bounds, both included.
     *
     * @param  int|float                $min     Smallest accepted value
     * @param  int|float                $max     Largest accepted value
     * @param  string|null              $message Message for this rule only
     * @param  string|null              $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return self
     * @throws InvalidArgumentException When a bound is not finite, $min is greater than $max, or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     */
    #[\NoDiscard('FloatRule::between() returns a new rule. The original is not modified.')]
    public function between(int|float $min, int|float $max, ?string $message = null, ?string $flag = null): self
    {
        $lower = self::bound($min);
        $upper = self::bound($max);
        if ($lower > $upper) {
            throw new InvalidArgumentException('between() needs min <= max, got ' . $min . ' and ' . $max . '.');
        }

        return $this->withCheck(
            'between',
            ['min' => $min, 'max' => $max],
            static fn (float $value): bool => $value >= $lower && $value <= $upper,
            $message,
            flag: $flag,
        );
    }

    /**
     * Fail unless the value is one of the given numbers.
     *
     * @param  array<array-key, int|float> $values  Accepted values; ints are compared as floats
     * @param  string|null                 $message Message for this rule only
     * @param  string|null                 $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return self
     * @throws InvalidArgumentException    When $values is empty, contains a non-finite number, or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     * @throws TypeError                   When a value in the list is not an int or a float
     */
    #[\NoDiscard('FloatRule::in() returns a new rule. The original is not modified.')]
    public function in(array $values, ?string $message = null, ?string $flag = null): self
    {
        $candidates = self::candidates($values, 'in');

        return $this->withCheck('in', ['values' => array_values($values)], static fn (float $value): bool => \in_array($value, $candidates, true), $message, flag: $flag);
    }

    /**
     * Fail when the value is one of the given numbers.
     *
     * @param  array<array-key, int|float> $values  Rejected values; ints are compared as floats
     * @param  string|null                 $message Message for this rule only
     * @param  string|null                 $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return self
     * @throws InvalidArgumentException    When $values is empty, contains a non-finite number, or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     * @throws TypeError                   When a value in the list is not an int or a float
     */
    #[\NoDiscard('FloatRule::notIn() returns a new rule. The original is not modified.')]
    public function notIn(array $values, ?string $message = null, ?string $flag = null): self
    {
        $candidates = self::candidates($values, 'notIn');

        return $this->withCheck('notIn', ['values' => array_values($values)], static fn (float $value): bool => !\in_array($value, $candidates, true), $message, flag: $flag);
    }

    /**
     * Read a finite float.
     *
     * @param  mixed              $value Raw value
     * @return float|TypeMismatch
     */
    protected function coerce(mixed $value): float|TypeMismatch
    {
        return NumberParser::float($value) ?? new TypeMismatch();
    }

    /**
     * Rule name reported on a type failure.
     *
     * @return string
     */
    protected function typeRule(): string
    {
        return 'float';
    }

    /**
     * Convert a bound to a float, rejecting NAN and INF.
     *
     * @param  int|float                $bound Bound as declared
     * @return float
     * @throws InvalidArgumentException When the bound is not finite
     */
    private static function bound(int|float $bound): float
    {
        $float = (float) $bound;
        if (!is_finite($float)) {
            throw new InvalidArgumentException('A bound must be a finite number.');
        }

        return $float;
    }

    /**
     * Convert a candidate list to floats.
     *
     * @param  array<array-key, mixed>  $values Candidates as declared
     * @param  string                   $rule   Rule name for the message
     * @return array<array-key, float>
     * @throws InvalidArgumentException When the list is empty or contains a non-finite number
     * @throws TypeError                When a value is not an int or a float
     */
    private static function candidates(array $values, string $rule): array
    {
        if ($values === []) {
            throw new InvalidArgumentException($rule . '() needs at least one value.');
        }
        $position = 0;
        foreach ($values as $value) {
            if (!\is_int($value) && !\is_float($value)) {
                throw new TypeError($rule . '() needs ints or floats, got ' . get_debug_type($value) . ' at position ' . $position . '.');
            }
            ++$position;
        }

        return array_map(self::bound(...), $values);
    }

    /**
     * Whether a validated value of this field can be the given value: any finite float.
     *
     * @internal Read by Validator to check the values of requiredIf() / when().
     *
     * @param  mixed $value Value given to requiredIf() / when()
     * @return bool
     */
    public function canHold(mixed $value): bool
    {
        return \is_float($value) && is_finite($value);
    }

    /**
     * The validated value as it is.
     *
     * @param  float $value Validated value
     * @return float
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
        return 'float';
    }
}
