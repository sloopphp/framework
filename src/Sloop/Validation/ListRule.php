<?php

declare(strict_types=1);

namespace Sloop\Validation;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Rules for a field that must be an array whose elements all have one type.
 *
 * Every element is validated with the same rule, and every element that fails
 * is reported: the errors are keyed by the path down to the element, so the
 * second element of `items` is `items.1`. Any array is accepted, not only a
 * list, and the keys of the input reach nothing the caller reads — the
 * validated value and the errors both count positions from zero.
 *
 * A rule on the number of elements runs before any of them is read, so no
 * element is reported alongside a failure there.
 */
final class ListRule extends ArrayRule
{
    use CountsElements;

    /**
     * Create a rule set for a list field.
     *
     * @param  FieldRule<covariant mixed>                                  $element         Rules every element must satisfy
     * @param  list<ArraySanitize|Closure(array<array-key, mixed>): mixed> $arraySanitizers Applied in order once the value is an array
     * @throws InvalidArgumentException                                    When the element declares same(), different(), requiredWith(), requiredIf() or when(), which have no sibling to name here
     */
    public function __construct(
        private readonly FieldRule $element,
        array $arraySanitizers,
    ) {
        if ($element->comparisons() !== []) {
            throw new InvalidArgumentException(
                'The element of list() cannot compare with another field: there is no set of siblings to name.',
            );
        }
        if ($element->requiredConditions() !== [] || $element->whens() !== []) {
            throw new InvalidArgumentException(
                'The element of list() cannot depend on another field: there is no set of siblings to name.',
            );
        }

        parent::__construct($arraySanitizers);
    }

    /**
     * Use this value when the field is empty (missing, null, or '').
     *
     * The default has to be a list already: the type of the field is what the
     * caller reads, and a default that is not one would break it without any
     * rule having failed.
     *
     * An element that is empty as the element rule reads it takes what an
     * empty element of an input would have taken: the element's own default,
     * or null. A `false`, a `0` and a `'0'` say something and are kept as
     * written. The default does not go through the element's sanitizers, so a
     * value only a sanitizer would empty (`'  '` under Sanitize::Trim) counts
     * as a value here.
     *
     * Every other element is taken the way the element's own default() takes
     * a value, and refused where that would refuse it.
     *
     * @param  array<array-key, mixed>  $value Value to use for an empty field
     * @return static
     * @throws InvalidArgumentException When $value is not a list, holds an empty element where the element is required, or holds a value the element rule refuses at declaration
     * @throws \LogicException          When the field is required or a default has already been declared
     */
    #[\NoDiscard('ListRule::default() returns a new rule. The original is not modified.')]
    public function default(array $value): static
    {
        return $this->withDefault($this->prepareElements($value));
    }

    /**
     * Fail when two elements have the same validated value.
     *
     * Elements are compared the way same() compares two fields: a date by the
     * instant it names, a decimal by its normalized digits, anything else with
     * `===` (so `1` and `'1'` never meet here: the element rule has already
     * given both one type), and the same inside an element that is itself a
     * list or a shape. An empty element is not compared, even where the element
     * rule fills in a default, and the rule does not run when an element failed
     * its own rules. The error is reported once, on the list.
     *
     * @param  string|null              $message Message for this rule only
     * @param  string|null              $flag    Flag the result raises when this rule fails (see ValidationResult::hasFlag())
     * @return static
     * @throws InvalidArgumentException When the element is a type no two inputs can share (a file), or the message template is malformed or has a placeholder the rule does not fill in, or the flag name is malformed
     */
    #[\NoDiscard('ListRule::distinct() returns a new rule. The original is not modified.')]
    public function distinct(?string $message = null, ?string $flag = null): static
    {
        if (!$this->element->comparesByValue()) {
            throw new InvalidArgumentException('distinct() cannot compare the elements of this list: no two inputs can share their value.');
        }

        // The rule receives what each element compares by, and null for an empty element.
        return $this->withElementsCheck(
            'distinct',
            static fn (array $compared): bool => !DistinctValues::hasDuplicate(array_filter($compared, static fn (mixed $item): bool => $item !== null)),
            $message,
            flag: $flag,
        );
    }

    /**
     * Prepare a value a container declares as the default of this field.
     *
     * @param  mixed                    $value Value the container's default holds for this field
     * @return mixed
     * @throws InvalidArgumentException When $value is not an array this list takes as a default
     */
    protected function prepareDefault(mixed $value): mixed
    {
        if (!\is_array($value)) {
            throw self::refusedDefault('an array', $value);
        }

        return $this->prepareElements($value);
    }

    /**
     * Hand out every element of the default the way the element hands out its own.
     *
     * @param  mixed                    $default Default as prepareElements() returned it
     * @param  DateTimeImmutable        $now     Time of the validation
     * @return mixed
     * @throws InvalidArgumentException When a date default cannot be read back as a date in the time zone of the validation
     */
    protected function outputOfDefault(mixed $default, DateTimeImmutable $now): mixed
    {
        return \is_array($default)
            ? array_map(fn (mixed $item): mixed => $item === null ? $this->element->evaluate(null, $now)->value : $this->element->outputOfDefault($item, $now), $default)
            : $default;
    }

    /**
     * Compare every element of the default the way the element compares its own.
     *
     * @param  mixed                    $default Default as prepareElements() returned it
     * @param  DateTimeImmutable        $now     Time of the validation
     * @return mixed
     * @throws InvalidArgumentException When a date default cannot be read back as a date in the time zone of the validation
     */
    protected function comparableOfDefault(mixed $default, DateTimeImmutable $now): mixed
    {
        return \is_array($default)
            ? array_map(fn (mixed $item): mixed => $item === null ? $this->element->evaluate(null, $now)->comparable : $this->element->comparableOfDefault($item, $now), $default)
            : $default;
    }

    /**
     * Prepare every element of a declared default with the element rule.
     *
     * @param  array<array-key, mixed>  $value Default as the caller declared it
     * @return list<mixed>
     * @throws InvalidArgumentException When $value is not a list, holds an empty element where the element is required, or holds a value the element rule refuses at declaration
     */
    private function prepareElements(array $value): array
    {
        if (!array_is_list($value)) {
            throw new InvalidArgumentException('The default of list() must be a list, and this one has other keys.');
        }

        $prepared = [];
        foreach ($value as $position => $item) {
            if (!$this->element->isEmpty($item)) {
                try {
                    $prepared[] = $this->element->prepareDefault($item);
                } catch (InvalidArgumentException $e) {
                    throw new InvalidArgumentException(
                        'The default of list() cannot hold its element at position ' . $position . ': ' . $e->getMessage(),
                        previous: $e,
                    );
                }
                continue;
            }

            // An empty element takes what it would have taken in an input, as
            // a key a shape's default says nothing for does. A required element
            // has no such value: every input holding it empty fails.
            if ($this->element->isRequired()) {
                throw new InvalidArgumentException(
                    'The default of list() has no value at position ' . $position . ', which is required.',
                );
            }
            // Kept as null and read through the element when handed out.
            $prepared[] = null;
        }

        return $prepared;
    }

    /**
     * Whether same() / different() can say anything about this field.
     *
     * A list of values no two inputs can share is one itself, so the element
     * answers for the list.
     *
     * @internal Read by Validator for both sides of a declared comparison.
     *
     * @return bool
     */
    public function comparesByValue(): bool
    {
        return $this->element->comparesByValue();
    }

    /**
     * Validate every element, keeping the failures of all of them.
     *
     * Not reached when a rule on the number of elements has failed.
     *
     * The rules reading the elements receive what each element compares by,
     * with null for an empty element, which they do not compare.
     *
     * @param  array<array-key, mixed>                                                 $typed Value of the declared type
     * @param  DateTimeImmutable                                                       $now   Time of the validation, handed on to every element
     * @return array{list<Failure>, array<array-key, mixed>, list<mixed>, list<mixed>}
     * @throws \UnexpectedValueException                                               When a sanitizer closure or a closure given to using() returns the wrong type
     * @throws \RuntimeException                                                       When PCRE aborts while a sanitizer is running, a file's stream cannot be read, or ICU cannot split a string into grapheme clusters or count them
     * @throws \InvalidArgumentException                                               When Rule::date()'s format cannot read back a limit, a default or today's date in the time zone of the validation
     */
    protected function validateChildren(mixed $typed, DateTimeImmutable $now): array
    {
        $failures   = [];
        $values     = [];
        $comparable = [];
        $elements   = [];
        foreach (array_values($typed) as $position => $item) {
            $outcome = $this->element->evaluate($item, $now);
            foreach ($outcome->failures as $failure) {
                $failures[] = $failure->under(
                    $position,
                    $this->element->displayLabel() ?? (string) $position,
                    $this->element->fieldMessage(),
                );
            }
            $values[]     = $outcome->value;
            $comparable[] = $outcome->comparable;
            // An empty element takes no part, even where the element rule fills in a default.
            $elements[] = $outcome->comparing ? $outcome->comparable : null;
        }

        return [$failures, $values, $comparable, $elements];
    }

    /**
     * The name of a rule given to using() inside what this field holds that has no message of its own, if any.
     *
     * @return string|null
     */
    #[\Override]
    protected function childUsingWithoutMessage(): ?string
    {
        return $this->element->usingWithoutMessage();
    }

    /**
     * Names of the flags the rules of the element declare.
     *
     * @return list<string>
     */
    #[\Override]
    protected function childFlags(): array
    {
        return $this->element->declaredFlags();
    }

    /**
     * Rules of an element, whatever the key; none when an array sanitizer closure can move the elements first.
     *
     * @param  int|string                      $key Key inside the value
     * @return FieldRule<covariant mixed>|null
     */
    #[\Override]
    public function childRule(int|string $key): ?FieldRule
    {
        return $this->reshapes() ? null : $this->element;
    }

    /**
     * Where the errors of the elements are reported: under any position, then the paths inside the element.
     *
     * @return list<list<string|null>>
     */
    #[\Override]
    protected function childErrorPaths(): array
    {
        return array_map(static fn (array $path): array => [null, ...$path], $this->element->errorPaths());
    }

    /**
     * This list itself when it declares no upper bound on its count, otherwise the first unbounded list inside its element.
     *
     * @return string|null
     */
    #[\Override]
    protected function childUnboundedList(): ?string
    {
        if (!$this->boundsCount()) {
            return '';
        }
        $inner = $this->element->unboundedList();

        if ($inner === null) {
            return null;
        }

        return $inner === '' ? '*' : '*.' . $inner;
    }
}
