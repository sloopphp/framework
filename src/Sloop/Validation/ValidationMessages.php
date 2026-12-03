<?php

declare(strict_types=1);

namespace Sloop\Validation;

use IntlException;
use InvalidArgumentException;
use LogicException;
use MessageFormatter;
use RuntimeException;

/**
 * Default validation messages and the application's overrides of them.
 *
 * The framework's messages live in `lang/en/validation.php` at the package
 * root (rule name => message). An application overrides them key by key with
 * its own `lang/en/validation.php`, loaded once at boot by the Application;
 * rules it does not list keep the framework's message. Without load() (a
 * Validator used on its own, or in a test) only the framework's messages apply.
 *
 * Messages are ICU MessageFormat patterns: `{label}` is the field's label and
 * the other placeholders are the rule's parameters. A single quote directly
 * before `{` is rejected, because ICU would print the placeholder literally;
 * quote a value with `"{value}"` or `「{value}」` instead. So is a placeholder
 * nothing fills in, which ICU would also print as it is written.
 *
 * @internal Loaded by the Application, used by FieldRule and read by Validator; an application
 *           overrides messages in its own lang/en/validation.php.
 */
final class ValidationMessages
{
    /**
     * Locale used to format messages.
     *
     * @var string
     */
    private const string LOCALE = 'en';

    /**
     * Parameters of each rule, which its messages can use next to `{label}`; a rule not listed has none.
     *
     * @var array<string, list<string>>
     */
    private const array PARAMETERS = [
        'decimal'            => ['precision', 'scale'],
        'minLength'          => ['min', 'unit'],
        'maxLength'          => ['max', 'unit'],
        'exactLength'        => ['length', 'unit'],
        'blockSize'          => ['size', 'unit'],
        'regex'              => ['pattern'],
        'in'                 => ['values'],
        'notIn'              => ['values'],
        'notContains'        => ['values'],
        'notContainsField'   => ['other'],
        'chars'              => ['chars', 'listed'],
        'notChars'           => ['chars', 'listed'],
        'minCharClasses'     => ['min', 'chars', 'listed'],
        'url'                => ['schemes'],
        'min'                => ['min'],
        'max'                => ['max'],
        'between'            => ['min', 'max'],
        'before'             => ['limit'],
        'beforeOrEqual'      => ['limit'],
        'after'              => ['limit'],
        'afterOrEqual'       => ['limit'],
        'beforeNow'          => ['limit'],
        'beforeOrEqualNow'   => ['limit'],
        'afterNow'           => ['limit'],
        'afterOrEqualNow'    => ['limit'],
        'beforeField'        => ['other'],
        'beforeOrEqualField' => ['other'],
        'afterField'         => ['other'],
        'afterOrEqualField'  => ['other'],
        'maxSize'            => ['max'],
        'mimeTypes'          => ['types'],
        'minCount'           => ['min'],
        'maxCount'           => ['max'],
        'betweenCount'       => ['min', 'max'],
        'exactCount'         => ['count'],
        'same'               => ['other'],
        'different'          => ['other'],
        'requiredWith'       => ['other'],
        'requiredIf'         => ['other', 'value'],
    ];

    /**
     * The framework's messages, read on first use.
     *
     * @var array<string, string>|null
     */
    private static ?array $defaults = null;

    /**
     * The application's messages, keyed by rule name.
     *
     * @var array<string, string>
     */
    private static array $overrides = [];

    /**
     * Whether load() has run.
     *
     * @var bool
     */
    private static bool $loaded = false;

    /**
     * Load the application's overrides from `<langPath>/en/validation.php`, if the file exists.
     *
     * @param  string                   $langPath Absolute path to the application's lang directory
     * @return void
     * @throws LogicException           If already loaded
     * @throws InvalidArgumentException If the file does not return a map of known rule names to valid message patterns, or a message has a placeholder its rule does not fill in
     */
    public static function load(string $langPath): void
    {
        if (self::$loaded) {
            throw new LogicException('Validation messages have already been loaded.');
        }

        $file = $langPath . \DIRECTORY_SEPARATOR . 'en' . \DIRECTORY_SEPARATOR . 'validation.php';
        if (is_file($file)) {
            $messages = self::readFile($file);
            $defaults = self::defaults();
            foreach ($messages as $rule => $message) {
                if (!isset($defaults[$rule])) {
                    throw new InvalidArgumentException('Unknown validation rule "' . $rule . '" in ' . $file . '.');
                }
                self::assertRulePlaceholders($rule, $message);
            }
            self::$overrides = $messages;
        }

        self::$loaded = true;
    }

    /**
     * Forget the loaded overrides (for tests).
     *
     * @return void
     */
    public static function reset(): void
    {
        self::$overrides = [];
        self::$loaded    = false;
    }

    /**
     * The message pattern for a rule: the application's if it has one, the framework's otherwise.
     *
     * @param  string         $rule Rule name
     * @return string
     * @throws LogicException When no message exists for the rule
     */
    public static function get(string $rule): string
    {
        return self::$overrides[$rule]
            ?? self::defaults()[$rule]
            ?? throw new LogicException('No validation message for rule "' . $rule . '".');
    }

    /**
     * Whether a rule name is one the framework's own rules use, ignoring case.
     *
     * Case is ignored so that a name like "Required" is not taken for a rule of
     * the application's own while it reads as the framework's.
     *
     * @internal Read by FieldRule::using(), which refuses these names.
     *
     * @param  string $rule Rule name
     * @return bool
     */
    public static function isFrameworkRule(string $rule): bool
    {
        return \array_key_exists(strtolower($rule), array_change_key_case(self::defaults()));
    }

    /**
     * Fill the placeholders of a message pattern.
     *
     * Lists are joined with ", ".
     *
     * @param  string                                                 $pattern Message pattern
     * @param  array<string, int|float|string|list<int|float|string>> $args    Values keyed by placeholder name
     * @return string
     * @throws RuntimeException                                       When ICU cannot format the pattern
     */
    public static function format(string $pattern, array $args): string
    {
        $values = [];
        foreach ($args as $name => $arg) {
            $values[$name] = \is_array($arg) ? implode(', ', $arg) : $arg;
        }

        $message = MessageFormatter::formatMessage(self::LOCALE, $pattern, $values);
        if ($message === false) {
            throw new RuntimeException('Could not format validation message "' . $pattern . '": ' . intl_get_error_message());
        }

        return $message;
    }

    /**
     * Reject a message given to one rule: a malformed pattern, or a placeholder other than `{label}` and the rule's parameters.
     *
     * @param  string                   $rule    Rule name; a name given to using() has no parameters
     * @param  string                   $pattern Message pattern
     * @return void
     * @throws InvalidArgumentException When the pattern is rejected
     */
    public static function assertRuleMessage(string $rule, string $pattern): void
    {
        self::assertValidPattern($pattern);
        self::assertRulePlaceholders($rule, $pattern);
    }

    /**
     * Reject a message used for every failure of a field: a malformed pattern, or a placeholder other than `{label}`.
     *
     * Only `{label}` is filled in whichever rule fails.
     *
     * @param  string                   $pattern Message pattern
     * @return void
     * @throws InvalidArgumentException When the pattern is rejected
     */
    public static function assertFieldMessage(string $pattern): void
    {
        self::assertValidPattern($pattern);

        $unknown = array_diff(MessagePlaceholders::names($pattern), ['label']);
        if ($unknown !== []) {
            throw new InvalidArgumentException(
                'Validation message "' . $pattern . '" has ' . self::braced($unknown) . ', but message() applies to every rule of the field '
                . 'and can only use {label}. Give a message that uses the parameters of a rule to that rule, with message:.',
            );
        }
    }

    /**
     * Reject a message pattern that ICU cannot parse or that quotes a placeholder with `'`.
     *
     * @param  string                   $pattern Message pattern
     * @return void
     * @throws InvalidArgumentException When the pattern is rejected
     */
    public static function assertValidPattern(string $pattern): void
    {
        if (str_contains($pattern, "'{")) {
            throw new InvalidArgumentException(
                'Validation message "' . $pattern . '" puts a single quote before "{", which ICU prints literally. '
                . 'Quote the value with "{value}" or 「{value}」 instead.',
            );
        }

        try {
            $formatter = MessageFormatter::create(self::LOCALE, $pattern);
        } catch (IntlException) {
            $formatter = null;
        }
        if ($formatter === null) {
            throw new InvalidArgumentException('Validation message "' . $pattern . '" is not a valid ICU message pattern.');
        }
    }

    /**
     * Reject a placeholder the rule does not fill in.
     *
     * @param  string                   $rule    Rule name
     * @param  string                   $pattern Message pattern ICU accepts
     * @return void
     * @throws InvalidArgumentException When the pattern has such a placeholder
     */
    private static function assertRulePlaceholders(string $rule, string $pattern): void
    {
        $known   = ['label', ...self::PARAMETERS[$rule] ?? []];
        $unknown = array_diff(MessagePlaceholders::names($pattern), $known);
        if ($unknown !== []) {
            throw new InvalidArgumentException(
                'Validation message "' . $pattern . '" has ' . self::braced($unknown) . ', which the rule "' . $rule . '" does not fill in. '
                . 'It can use ' . self::braced($known) . '.',
            );
        }
    }

    /**
     * Write placeholder names as a list of placeholders.
     *
     * @param  array<int, string> $names Placeholder names
     * @return string
     */
    private static function braced(array $names): string
    {
        return '{' . implode('}, {', $names) . '}';
    }

    /**
     * The framework's messages, read from the package's lang directory on first use.
     *
     * @return array<string, string>
     */
    private static function defaults(): array
    {
        return self::$defaults ??= self::readFile(\dirname(__DIR__, 3) . '/lang/en/validation.php');
    }

    /**
     * Read a message file.
     *
     * @param  string                   $file Absolute path to a PHP file returning rule name => message
     * @return array<string, string>
     * @throws InvalidArgumentException When the file does not return a map of strings to valid message patterns
     */
    private static function readFile(string $file): array
    {
        $contents = require $file;
        if (!\is_array($contents)) {
            throw new InvalidArgumentException('Validation message file ' . $file . ' must return an array.');
        }

        $messages = [];
        foreach ($contents as $rule => $message) {
            if (!\is_string($rule) || !\is_string($message)) {
                throw new InvalidArgumentException('Validation message file ' . $file . ' must map rule names to strings.');
            }
            self::assertValidPattern($message);
            $messages[$rule] = $message;
        }

        return $messages;
    }
}
