<?php

declare(strict_types=1);

namespace Sloop\Debug;

use Closure;
use ReflectionClass;
use ReflectionException;
use ReflectionFunction;
use Sloop\Terminal\Style;
use UnitEnum;

/**
 * Reads values into the nodes of a dump.
 *
 * Reading changes nothing in the values: property hooks do not run and a lazy
 * object stays uninitialized. __debugInfo() is called where a class has it.
 *
 * @internal Used by dump() and dd().
 */
final class TreeBuilder
{
    /**
     * Number of entries shown in one dump.
     *
     * @var int
     */
    public const int MAX_ENTRIES = 2500;

    /**
     * Number of levels of entries shown.
     *
     * @var int
     */
    public const int MAX_DEPTH = 10;

    /**
     * Entries that can still be shown.
     *
     * @var int
     */
    private int $remaining = self::MAX_ENTRIES;

    /**
     * Objects whose entries are shown, by object ID.
     *
     * @var array<int, true>
     */
    private array $seen = [];

    /**
     * Nodes whose entries are still to be read: the node, the entries and their level.
     *
     * @var list<array{Node, array<array-key, mixed>, int}>
     */
    private array $pending = [];

    /**
     * Read the values.
     *
     * The levels are read one after another, so that a value with many entries
     * does not take the place of its siblings.
     *
     * @param  array<array-key, mixed> $values Values to read
     * @return array<array-key, Node>
     * @throws ReflectionException     Declared by ReflectionFunction; a closure in hand always resolves
     */
    public static function build(array $values): array
    {
        $builder = new self();
        $nodes   = array_map(static fn (mixed $value): Node => $builder->node($value, 1), $values);

        for ($next = 0; isset($builder->pending[$next]); $next++) {
            $builder->fill(...$builder->pending[$next]);
        }

        return $nodes;
    }

    /**
     * Read the entries of a node, as far as the limits allow.
     *
     * @param  Node                    $node    Node to add the entries to
     * @param  array<array-key, mixed> $entries Entries to read
     * @param  int                     $level   Level the entries are at, 1 for the entries of a dumped value
     * @return void
     * @throws ReflectionException     Declared by ReflectionFunction; a closure in hand always resolves
     */
    private function fill(Node $node, array $entries, int $level): void
    {
        $shown            = $level > self::MAX_DEPTH ? 0 : min($this->remaining, \count($entries));
        $this->remaining -= $shown;
        $node->cut        = \count($entries) - $shown;

        foreach (\array_slice($entries, 0, $shown, true) as $key => $value) {
            $node->entries[] = [$node->quoted ? (string) $key : self::propertyLabel((string) $key), $this->node($value, $level + 1)];
        }
    }

    /**
     * The node of a value, with its entries left for later.
     *
     * @param  mixed               $value Value to read
     * @param  int                 $level Level its entries are at
     * @return Node
     * @throws ReflectionException Declared by ReflectionFunction; a closure in hand always resolves
     */
    private function node(mixed $value, int $level): Node
    {
        return match (true) {
            $value === null, \is_bool($value) => new Node(json_encode($value, \JSON_THROW_ON_ERROR), Style::Yellow, $value),
            \is_int($value)                   => new Node((string) $value, Style::Cyan, $value),
            \is_float($value)                 => new Node(var_export($value, true), Style::Cyan, is_finite($value) ? $value : ['@float' => var_export($value, true)]),
            \is_string($value)                => new Node('"' . self::oneLine($value) . '" (' . \strlen($value) . ')', Style::Green, $value),
            \is_array($value)                 => $this->arrayNode($value, $level),
            \is_object($value)                => $this->objectNode($value, $level),
            default                           => self::resourceNode($value),
        };
    }

    /**
     * The node of an array.
     *
     * @param  array<array-key, mixed> $value Array to read
     * @param  int                     $level Level its entries are at
     * @return Node
     */
    private function arrayNode(array $value, int $level): Node
    {
        if ($value === []) {
            return new Node('[]', null, []);
        }

        $node            = new Node('array(' . \count($value) . ')', null, [], '[', ']', true);
        $this->pending[] = [$node, $value, $level];

        return $node;
    }

    /**
     * The node of an object.
     *
     * @param  object              $value Object to read
     * @param  int                 $level Level its entries are at
     * @return Node
     * @throws ReflectionException Declared by ReflectionFunction; a closure in hand always resolves
     */
    private function objectNode(object $value, int $level): Node
    {
        $class = get_debug_type($value);
        if ($value instanceof UnitEnum) {
            return new Node($class . '::' . $value->name, Style::Yellow, ['@enum' => $class . '::' . $value->name]);
        }

        $id    = spl_object_id($value);
        $label = $class . ' #' . $id;
        if (isset($this->seen[$id])) {
            return new Node($label . ' (shown elsewhere)', Style::Bold, ['@class' => $class, '@id' => $id, '@seen' => true]);
        }

        $entries = self::entriesOf($value);
        $head    = ['@class' => $class, '@id' => $id];
        if ($entries === []) {
            return new Node($label . ' {}', Style::Bold, $head);
        }

        // An object below the last level is shown without entries, so a later sight of it must not point here.
        if ($level <= self::MAX_DEPTH) {
            $this->seen[$id] = true;
        }
        $node            = new Node($label, Style::Bold, $head, '{', '}');
        $this->pending[] = [$node, $entries, $level];

        return $node;
    }

    /**
     * What to show inside an object.
     *
     * @param  object                  $value Object to read
     * @return array<array-key, mixed>
     * @throws ReflectionException     Declared by ReflectionFunction; a closure in hand always resolves
     */
    private static function entriesOf(object $value): array
    {
        if ($value instanceof Closure) {
            $function = new ReflectionFunction($value);

            return $function->isInternal()
                ? ['function' => $function->getName()]
                : ['file' => $function->getFileName() . ':' . $function->getStartLine()];
        }

        // __debugInfo() reads the properties, which would initialize a lazy object.
        if (method_exists($value, '__debugInfo') && !new ReflectionClass($value)->isUninitializedLazyObject($value)) {
            $info = $value->__debugInfo();

            return \is_array($info) ? $info : [];
        }

        return (array) $value;
    }

    /**
     * The node of a resource, open or closed.
     *
     * @param  mixed $value Resource
     * @return Node
     */
    private static function resourceNode(mixed $value): Node
    {
        $type = \is_resource($value) ? get_resource_type($value) : 'closed';

        return new Node('resource(' . $type . ')', Style::Yellow, ['@resource' => $type]);
    }

    /**
     * The name of a property with its visibility, from the key of an object cast to an array.
     *
     * The key is the bare name for a public property. A protected one has "*"
     * between null bytes before the name, a private one the declaring class.
     *
     * @param  string $key Key to read
     * @return string
     */
    private static function propertyLabel(string $key): string
    {
        if (!str_starts_with($key, "\0")) {
            return $key;
        }

        // The class name of an anonymous class holds a null byte of its own, followed by its path.
        $parts = explode("\0", $key);

        return array_last($parts) . ':' . ($parts[1] === '*' ? 'protected' : $parts[1] . ':private');
    }

    /**
     * The text with line feeds and tabs written as \n and \t.
     *
     * @param  string $text Text to write on one line
     * @return string
     */
    public static function oneLine(string $text): string
    {
        return strtr($text, ["\n" => '\n', "\t" => '\t']);
    }
}
