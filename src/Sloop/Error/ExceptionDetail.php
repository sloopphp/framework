<?php

declare(strict_types=1);

namespace Sloop\Error;

use Throwable;
use UConverter;
use UnitEnum;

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
     * What PHP puts after "@anonymous" in the name of an anonymous class: a NUL byte, the path and line, and a key.
     *
     * @var string
     */
    private const string ANONYMOUS_CLASS_PATH = '/\0.*?:\d+\$[0-9a-f]+/s';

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
            $owner = isset($frame['class']) ? $frame['class'] . ($frame['type'] ?? '::') : '';
            $call  = self::withoutPaths($owner . $frame['function']);
            $args  = array_map(self::argument(...), $frame['args'] ?? []);

            $trace[] = self::utf8($place . ' ' . $call) . '(' . implode(', ', $args) . ')';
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
            \is_string($value)         => self::quoted($value),
            \is_array($value)          => 'array(' . \count($value) . ')',
            \is_scalar($value)         => var_export($value, true),
            $value instanceof UnitEnum => self::utf8($value::class . '::' . $value->name),
            default                    => self::utf8(get_debug_type($value)),
        };
    }

    /**
     * Write a string in quotes, cut after MAX_CHARACTERS characters.
     *
     * Characters are code points, not graphemes: a grapheme has no longest
     * length in bytes, which the cut below needs.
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
     * Drop the paths from the names of anonymous classes in a call.
     *
     * The name of a closure holds the name of the class it was made in.
     *
     * @param  string $call Class and function name as PHP gives them
     * @return string
     */
    private static function withoutPaths(string $call): string
    {
        return preg_replace(self::ANONYMOUS_CLASS_PATH, '', $call) ?? $call;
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
