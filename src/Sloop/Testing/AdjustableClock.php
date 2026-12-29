<?php

declare(strict_types=1);

namespace Sloop\Testing;

use DateTimeImmutable;
use DateTimeInterface;
use Psr\Clock\ClockInterface;

/**
 * A clock that reads the application's own clock until it is frozen.
 *
 * TestCase puts it in the container before the test runs, so an object that
 * took the clock earlier in the test also reads the frozen time.
 *
 * @internal Used by TestCase; tests call TestCase::freezeTime().
 */
final class AdjustableClock implements ClockInterface
{
    /**
     * The time every reading returns, or null while the inner clock is read.
     *
     * @var DateTimeImmutable|null
     */
    private ?DateTimeImmutable $frozen = null;

    /**
     * Create the clock.
     *
     * @param ClockInterface $inner Clock read until freeze() is called
     */
    public function __construct(private readonly ClockInterface $inner)
    {
    }

    /**
     * Make every later reading return the given time.
     *
     * @param  DateTimeInterface $now Time to return, in the time zone it carries
     * @return void
     */
    public function freeze(DateTimeInterface $now): void
    {
        $this->frozen = DateTimeImmutable::createFromInterface($now);
    }

    /**
     * The frozen time, or the time of the inner clock.
     *
     * @return DateTimeImmutable
     */
    public function now(): DateTimeImmutable
    {
        return $this->frozen ?? $this->inner->now();
    }
}
