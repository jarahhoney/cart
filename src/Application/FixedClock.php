<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\StoreCalendar;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Always returns the same moment. Used by tests and by APP_NOW.
 */
final class FixedClock implements Clock
{
    public function __construct(private readonly DateTimeImmutable $now)
    {
    }

    /** Parses a date-time string; without an explicit offset it is read as store (Moscow) time. */
    public static function at(string $dateTime): self
    {
        return new self(new DateTimeImmutable($dateTime, new DateTimeZone(StoreCalendar::TIMEZONE)));
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}
