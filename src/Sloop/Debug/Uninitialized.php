<?php

declare(strict_types=1);

namespace Sloop\Debug;

/**
 * Stands in a dump for a typed property that holds no value yet.
 *
 * @internal Used by dump() and dd().
 */
final readonly class Uninitialized
{
    /**
     * Create a stand-in.
     *
     * @param string $type Declared type of the property
     */
    public function __construct(
        public string $type,
    ) {
    }
}
