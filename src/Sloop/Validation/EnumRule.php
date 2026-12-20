<?php

declare(strict_types=1);

namespace Sloop\Validation;

use BackedEnum;
use Closure;
use InvalidArgumentException;
use ReflectionEnum;
use TypeError;

/**
 * Rules for a field whose validated value is a case of a backed enum.
 *
 * The input is the case's backing value. For an int-backed enum, a string of
 * the form `-?\d+` is read as an int first (the same rule as Rule::int()); for
 * a string-backed enum only a string is accepted. A case of the enum itself is
 * accepted as is.
 *
 * @template E of BackedEnum
 *
 * @extends FieldRule<E, E>
 */
final class EnumRule extends FieldRule
{
    /**
     * Whether the enum is backed by int (otherwise by string).
     *
     * @var bool
     */
    private readonly bool $intBacked;

    /**
     * Create the rule set.
     *
     * @param  class-string<E>                        $enum       Backed enum class
     * @param  list<Sanitize|Closure(string): string> $sanitizers Sanitizers applied before validation, in order
     * @throws InvalidArgumentException               When $enum is not a backed enum
     */
    public function __construct(
        private readonly string $enum,
        array $sanitizers,
    ) {
        if (!is_subclass_of($enum, BackedEnum::class)) {
            throw new InvalidArgumentException('enum() needs a backed enum, got ' . $enum . '.');
        }
        $this->intBacked = (string) new ReflectionEnum($enum)->getBackingType() === 'int';
        parent::__construct($sanitizers);
    }

    /**
     * Use this case when the field is empty.
     *
     * @param  E                        $value Case to use for an empty field
     * @return self<E>
     * @throws InvalidArgumentException When the case belongs to another enum
     * @throws \LogicException          When the field is required or a default has already been declared
     */
    #[\NoDiscard('EnumRule::default() returns a new rule. The original is not modified.')]
    public function default(BackedEnum $value): self
    {
        return $this->withDefault($this->caseOf($value));
    }

    /**
     * Prepare a value a container declares as the default of this field.
     *
     * @param  mixed                    $value Value the container's default holds for this field
     * @return mixed
     * @throws InvalidArgumentException When the value is not a case of the enum of this field
     */
    protected function prepareDefault(mixed $value): mixed
    {
        if (!$value instanceof BackedEnum) {
            throw self::refusedDefault('a case of ' . $this->enum, $value);
        }

        return $this->caseOf($value);
    }

    /**
     * Fail unless the value is one of the given cases.
     *
     * @param  array<array-key, E>      $cases   Accepted cases
     * @param  string|null              $message Message for this rule only
     * @param  string|null              $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return self<E>
     * @throws InvalidArgumentException When $cases is empty, holds a case of another enum, or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     * @throws TypeError                When an entry of the list is not a backed enum case
     */
    #[\NoDiscard('EnumRule::in() returns a new rule. The original is not modified.')]
    public function in(array $cases, ?string $message = null, ?string $flag = null): self
    {
        $this->assertCases($cases, 'in');

        return $this->withCheck('in', ['values' => self::backingValues($cases)], static fn (BackedEnum $value): bool => \in_array($value, $cases, true), $message, flag: $flag);
    }

    /**
     * Fail when the value is one of the given cases.
     *
     * @param  array<array-key, E>      $cases   Rejected cases
     * @param  string|null              $message Message for this rule only
     * @param  string|null              $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return self<E>
     * @throws InvalidArgumentException When $cases is empty, holds a case of another enum, or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     * @throws TypeError                When an entry of the list is not a backed enum case
     */
    #[\NoDiscard('EnumRule::notIn() returns a new rule. The original is not modified.')]
    public function notIn(array $cases, ?string $message = null, ?string $flag = null): self
    {
        $this->assertCases($cases, 'notIn');

        return $this->withCheck('notIn', ['values' => self::backingValues($cases)], static fn (BackedEnum $value): bool => !\in_array($value, $cases, true), $message, flag: $flag);
    }

    /**
     * Read a case from its backing value.
     *
     * @param  mixed          $value Raw value
     * @return E|TypeMismatch
     */
    protected function coerce(mixed $value): BackedEnum|TypeMismatch
    {
        if ($value instanceof $this->enum) {
            return $value;
        }

        $backing = $this->intBacked ? NumberParser::int($value) : (\is_string($value) ? $value : null);

        return ($backing === null ? null : $this->enum::tryFrom($backing)) ?? new TypeMismatch();
    }

    /**
     * Rule name reported on a type failure.
     *
     * @return string
     */
    protected function typeRule(): string
    {
        return 'enum';
    }

    /**
     * Read a declared default as a case of this field's own enum.
     *
     * @param  BackedEnum               $value Case as the caller declared it
     * @return E
     * @throws InvalidArgumentException When the case belongs to another enum
     */
    private function caseOf(BackedEnum $value): BackedEnum
    {
        if (!$value instanceof $this->enum) {
            throw new InvalidArgumentException('default() needs a case of ' . $this->enum . ', got ' . $value::class . '.');
        }

        return $value;
    }

    /**
     * Reject an empty list or a case of another enum.
     *
     * @param  array<array-key, mixed>  $cases Cases as declared
     * @param  string                   $rule  Rule name for the message
     * @return void
     * @throws InvalidArgumentException When the list is empty or holds a case of another backed enum
     * @throws TypeError                When an entry is not a backed enum case
     */
    private function assertCases(array $cases, string $rule): void
    {
        if ($cases === []) {
            throw new InvalidArgumentException($rule . '() needs at least one case.');
        }
        $position = 0;
        foreach ($cases as $case) {
            if (!$case instanceof BackedEnum) {
                throw new TypeError($rule . '() needs cases of ' . $this->enum . ', got ' . get_debug_type($case) . ' at position ' . $position . '.');
            }
            ++$position;
            if (!$case instanceof $this->enum) {
                throw new InvalidArgumentException($rule . '() needs cases of ' . $this->enum . ', got ' . $case::class . '.');
            }
        }
    }

    /**
     * Backing values of the cases, for the error parameters.
     *
     * @param  array<array-key, BackedEnum> $cases Cases
     * @return list<int|string>
     */
    private static function backingValues(array $cases): array
    {
        return array_values(array_map(static fn (BackedEnum $case): int|string => $case->value, $cases));
    }

    /**
     * Whether a validated value of this field can be the given value: a case of its enum.
     *
     * @internal Read by Validator to check the values of requiredIf() / when().
     *
     * @param  mixed $value Value given to requiredIf() / when()
     * @return bool
     */
    public function canHold(mixed $value): bool
    {
        return $value instanceof $this->enum;
    }

    /**
     * The validated value as it is.
     *
     * @param  E $value Validated value
     * @return E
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
        return ltrim($this->enum, '\\');
    }
}
