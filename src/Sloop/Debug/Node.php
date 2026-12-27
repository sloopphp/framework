<?php

declare(strict_types=1);

namespace Sloop\Debug;

use Sloop\Terminal\Style;

/**
 * One value of a dump, ready to be written in any form.
 *
 * @internal Used by dump() and dd().
 */
final class Node
{
    /**
     * Entries shown, as pairs of the label and the node.
     *
     * @var list<array{string, Node}>
     */
    public array $entries = [];

    /**
     * Number of entries left out.
     *
     * @var int
     */
    public int $cut = 0;

    /**
     * Create a node without entries.
     *
     * @param string     $label  Text of the value, or of the head of a value with entries
     * @param Style|null $style  Style of the label
     * @param mixed      $json   Value to write as JSON; for a value with entries, the members that come before them
     * @param string     $open   Bracket before the entries, empty when the value has none
     * @param string     $close  Bracket after the entries
     * @param bool       $quoted Whether string keys are shown in quotes, as in an array
     * @param bool       $list   Whether the entries are written to JSON as a list
     */
    public function __construct(
        public readonly string $label,
        public readonly ?Style $style,
        public readonly mixed $json,
        public readonly string $open = '',
        public readonly string $close = '',
        public readonly bool $quoted = false,
        public readonly bool $list = false,
    ) {
    }

    /**
     * The value to pass to json_encode().
     *
     * @return mixed
     */
    public function toJson(): mixed
    {
        $json = $this->json;
        if (!\is_array($json)) {
            return $json;
        }

        foreach ($this->entries as [$key, $node]) {
            $json[$key] = $node->toJson();
        }
        if ($this->cut > 0) {
            $cut = ['@cut' => $this->cut];

            // A list stays a list, with the mark as its last item.
            return $this->list ? [...$json, $cut] : $json + $cut;
        }

        return $json;
    }
}
