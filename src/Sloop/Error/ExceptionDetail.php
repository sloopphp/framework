<?php

declare(strict_types=1);

namespace Sloop\Error;

use Throwable;
use UConverter;

/**
 * Describes an exception for a developer, in text any response can carry.
 *
 * Every string is valid UTF-8 and every argument is short text, so the result
 * can be encoded as JSON whatever the values in the stack trace are.
 *
 * @internal Used by Application for the errors it answers while app.debug is true.
 */
final class ExceptionDetail
{
    /**
     * Characters of a string argument that are shown.
     *
     * @var int
     */
    private const int MAX_CHARACTERS = 32;

    /**
     * Longest a character is in UTF-8, in bytes.
     *
     * @var int
     */
    private const int MAX_CHARACTER_BYTES = 4;

    /**
     * Describe an exception and the exceptions that caused it, the outermost first.
     *
     * Arguments appear when PHP collected them (zend.exception_ignore_args is
     * off); a parameter marked #[SensitiveParameter] shows no value.
     *
     * @param  Throwable                                                                                $exception Exception to describe
     * @return non-empty-list<array{class: string, message: string, file: string, trace: list<string>}>
     */
    public static function of(Throwable $exception): array
    {
        $details = [self::describe($exception)];
        while (($exception = $exception->getPrevious()) !== null) {
            $details[] = self::describe($exception);
        }

        return $details;
    }

    /**
     * Describe one exception without its causes.
     *
     * @param  Throwable                                                                $exception Exception to describe
     * @return array{class: string, message: string, file: string, trace: list<string>}
     */
    private static function describe(Throwable $exception): array
    {
        $trace = [];
        foreach ($exception->getTrace() as $frame) {
            $place = isset($frame['file'], $frame['line']) ? $frame['file'] . ':' . $frame['line'] : '[internal function]';
            $owner = isset($frame['class']) ? self::className($frame['class']) . ($frame['type'] ?? '::') : '';
            $args  = array_map(self::argument(...), $frame['args'] ?? []);

            $trace[] = self::utf8($place . ' ' . $owner . $frame['function']) . '(' . implode(', ', $args) . ')';
        }

        return [
            'class'   => self::utf8(get_debug_type($exception)),
            'message' => self::utf8($exception->getMessage()),
            'file'    => self::utf8($exception->getFile() . ':' . $exception->getLine()),
            'trace'   => $trace,
        ];
    }

    /**
     * Write an argument as short text.
     *
     * @param  mixed  $value Argument of a call in the stack trace
     * @return string
     */
    private static function argument(mixed $value): string
    {
        return match (true) {
            \is_string($value) => self::quoted($value),
            \is_array($value)  => 'array(' . \count($value) . ')',
            \is_scalar($value) => var_export($value, true),
            default            => self::utf8(get_debug_type($value)),
        };
    }

    /**
     * Write a string in quotes, cut after MAX_CHARACTERS characters.
     *
     * @param  string $value String argument
     * @return string
     */
    private static function quoted(string $value): string
    {
        // Cut before converting: the same long string can be in every frame of a deep trace.
        $head = self::utf8(substr($value, 0, (self::MAX_CHARACTERS + 1) * self::MAX_CHARACTER_BYTES));

        return mb_strlen($head, 'UTF-8') > self::MAX_CHARACTERS
            ? "'" . mb_substr($head, 0, self::MAX_CHARACTERS, 'UTF-8') . "...'"
            : "'" . $head . "'";
    }

    /**
     * Drop the path PHP puts after a NUL byte in the name of an anonymous class.
     *
     * @param  string $class Class name as PHP gives it
     * @return string
     */
    private static function className(string $class): string
    {
        return explode("\0", $class)[0];
    }

    /**
     * Replace the bytes that are not UTF-8 with U+FFFD.
     *
     * @param  string $text Text to repair
     * @return string
     */
    private static function utf8(string $text): string
    {
        // Not mb_scrub(): what it writes in place of the bytes follows the
        // mbstring settings of the process.
        return UConverter::transcode($text, 'UTF-8', 'UTF-8');
    }
}
