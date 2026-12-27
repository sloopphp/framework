<?php

declare(strict_types=1);

namespace Sloop\Debug;

use Exception;
use JsonException;
use ReflectionException;
use RuntimeException;
use Sloop\Security\Html;
use Sloop\Terminal\Output;
use Sloop\Terminal\Style;
use Sloop\Terminal\Text;
use Sloop\Terminal\WriteException;

/**
 * Writes the values given to dump() and dd().
 *
 * @internal Used by dump() and dd().
 */
final class Dumper
{
    /**
     * Flags passed to json_encode().
     *
     * A dump can reach a browser as text/html, so < and > are written as \u escapes.
     *
     * @var int
     */
    private const int JSON_FLAGS = \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE
        | \JSON_PRESERVE_ZERO_FRACTION | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR;

    /**
     * Write the values to the output, in the form that suits it.
     *
     * @param  array<array-key, mixed> $values Values to write, named arguments under their names
     * @param  bool                    $ends   Whether the script ends here, so that a response holds nothing after the dump
     * @return void
     * @throws JsonException           Declared by json_encode(); the tree holds nothing it refuses
     * @throws ReflectionException     Declared by the reflection of closures and __debugInfo(); what is asked about always exists
     * @throws RuntimeException        If PCRE fails on a value
     * @throws WriteException          If the terminal does not take the output and PHP reports it
     */
    public static function write(array $values, bool $ends = false): void
    {
        $format = self::requestedFormat();
        $place  = self::place();
        if ($format !== Format::Text) {
            // Read before the headers are set: if __debugInfo() throws, the error response sets its own.
            $text = self::format($values, $format, $place);
            if ($ends) {
                self::sendHeaders($format);
            }
            echo $text;

            return;
        }

        // STDOUT bypasses output buffers, so it is written to only when there is none and it can show colors.
        // Anywhere else php://output is used, which ends the script quietly on a closed pipe, as echo does.
        // A process that detaches from its terminal closes STDOUT; the constant stays.
        $terminal = ob_get_level() === 0 && \defined('STDOUT') && \is_resource(\STDOUT) && stream_isatty(\STDOUT);
        $stream   = $terminal ? \STDOUT : fopen('php://output', 'wb');
        if ($stream !== false) {
            $output = new Output($stream);
            foreach (self::lines(TreeBuilder::build($values), $place) as $parts) {
                $output->line(...$parts);
            }
        }
    }

    /**
     * Send the headers of a response that ends with a dump.
     *
     * Does nothing when output has already sent the headers, and keeps a type that was set for output still in a buffer.
     *
     * @param  Format $format Form of the dump
     * @return void
     */
    private static function sendHeaders(Format $format): void
    {
        if (headers_sent()) {
            return;
        }

        http_response_code(500);
        header('X-Content-Type-Options: nosniff');
        // Output still in a buffer was written for the type that was set: JSON read as HTML would run its tags.
        $typed = preg_grep('/^Content-Type:/i', headers_list()) !== [];
        if (!$typed || array_sum(array_column(ob_get_status(true), 'buffer_used')) === 0) {
            header('Content-Type: ' . ($format === Format::Html ? 'text/html; charset=utf-8' : 'application/json'));
        }
    }

    /**
     * The values in a form, as a string.
     *
     * @param  array<array-key, mixed> $values Values to write, named arguments under their names
     * @param  Format                  $format Form to write them in; the text form has no styles
     * @param  string                  $place  File and line of the call
     * @return string
     * @throws JsonException           Declared by json_encode(); the tree holds nothing it refuses
     * @throws ReflectionException     Declared by the reflection of closures and __debugInfo(); what is asked about always exists
     */
    public static function format(array $values, Format $format, string $place): string
    {
        $nodes = TreeBuilder::build($values);
        if ($format === Format::Json) {
            $json = array_map(static fn (Node $node): mixed => $node->toJson(), $nodes);

            return json_encode(['dump' => $place, 'values' => $json], self::JSON_FLAGS) . "\n";
        }

        $text = '';
        foreach (self::lines($nodes, $place) as $parts) {
            foreach ($parts as $part) {
                $text .= $format === Format::Html ? self::html($part) : $part->text;
            }
            $text .= "\n";
        }

        return $format === Format::Html ? '<pre>' . $text . "</pre>\n" : $text;
    }

    /**
     * The form for the current request or command.
     *
     * @return Format
     */
    private static function requestedFormat(): Format
    {
        return Format::suiting(\PHP_SAPI, $_SERVER['HTTP_ACCEPT'] ?? null);
    }

    /**
     * The file and line dump() or dd() was called from.
     *
     * @return string
     */
    private static function place(): string
    {
        $inHelper = false;
        foreach (new Exception()->getTrace() as $frame) {
            $inHelper = $inHelper || (!isset($frame['class']) && \in_array($frame['function'], ['dump', 'dd'], true));
            // A call made by PHP itself, such as from array_map(), has no file.
            if ($inHelper && isset($frame['file'], $frame['line'])) {
                return $frame['file'] . ':' . $frame['line'];
            }
        }

        return 'unknown';
    }

    /**
     * The lines of a dump, each as its parts.
     *
     * @param  array<array-key, Node> $nodes Nodes to write
     * @param  string                 $place File and line of the call
     * @return iterable<list<Text>>
     */
    private static function lines(array $nodes, string $place): iterable
    {
        yield [new Text($place, Style::Underline)];
        foreach ($nodes as $name => $node) {
            yield from self::nodeLines($node, \is_string($name) ? TreeBuilder::oneLine($name) . ': ' : '', '');
        }
    }

    /**
     * The lines of a node and its entries.
     *
     * @param  Node                 $node   Node to write
     * @param  string               $prefix Text before the label, such as the key
     * @param  string               $indent Spaces before the line
     * @return iterable<list<Text>>
     */
    private static function nodeLines(Node $node, string $prefix, string $indent): iterable
    {
        $label = $node->style === null ? new Text($node->label) : new Text($node->label, $node->style);
        yield [new Text($indent . $prefix), $label, new Text($node->open === '' ? '' : ' ' . $node->open)];
        if ($node->open === '') {
            return;
        }

        foreach ($node->entries as [$key, $entry]) {
            // The key of an array is written as PHP would: 0 for an integer, "0a" for a string.
            $name = $node->quoted && (string) (int) $key !== $key ? '"' . $key . '"' : $key;
            yield from self::nodeLines($entry, TreeBuilder::oneLine($name) . ' => ', $indent . '  ');
        }
        if ($node->cut > 0) {
            yield [new Text($indent . '  ... ' . $node->cut . ' more')];
        }
        yield [new Text($indent . $node->close)];
    }

    /**
     * A part of a line as HTML.
     *
     * @param  Text   $part Part to write
     * @return string
     */
    private static function html(Text $part): string
    {
        $text = Html::escape($part->text);
        $css  = match ($part->styles[0] ?? null) {
            Style::Bold      => 'font-weight:bold',
            Style::Underline => 'text-decoration:underline',
            Style::Green     => 'color:green',
            Style::Cyan      => 'color:teal',
            Style::Yellow    => 'color:darkorange',
            default          => '',
        };

        return $css === '' ? $text : '<span style="' . $css . '">' . $text . '</span>';
    }
}
