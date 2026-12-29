<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Testing;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Sloop\Clock\FrozenClock;
use Sloop\Testing\AdjustableClock;

final class AdjustableClockTest extends TestCase
{
    public function testReadsTheInnerClockUntilFrozen(): void
    {
        $inner = new DateTimeImmutable('1999-01-01');
        $clock = new AdjustableClock(new FrozenClock($inner));

        $this->assertEquals($inner, $clock->now());

        $clock->freeze(new DateTimeImmutable('2001-02-03'));

        $this->assertSame('2001-02-03', $clock->now()->format('Y-m-d'));
    }

    public function testKeepsTheTimeZoneAndIsNotMovedByTheGivenObject(): void
    {
        $given = new DateTime('2001-02-03 04:05:06', new DateTimeZone('Asia/Tokyo'));
        $clock = new AdjustableClock(new FrozenClock(new DateTimeImmutable()));
        $clock->freeze($given);
        $given->modify('+1 day');

        $this->assertSame('2001-02-03T04:05:06+09:00', $clock->now()->format(\DATE_ATOM));
    }
}
