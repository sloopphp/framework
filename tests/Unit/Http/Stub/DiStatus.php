<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Http\Stub;

/**
 * Backed enum a controller parameter can declare, to check that an enum counts as a class type.
 */
enum DiStatus: string
{
    case Open = 'open';
}
