<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Foundation\Stub\Service;

enum ReserveFailure
{
    case OutOfStock;
    case NotFound;
}
