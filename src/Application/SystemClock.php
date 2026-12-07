<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\StoreCalendar;
use DateTimeImmutable;
use DateTimeZone;

final class SystemClock implements Clock
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone(StoreCalendar::TIMEZONE));
    }
}
