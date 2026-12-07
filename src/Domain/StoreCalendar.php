<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Promotion and promo code dates are calendar dates in the store's time zone.
 */
final class StoreCalendar
{
    public const TIMEZONE = 'Europe/Moscow';

    /** The store-local calendar date (Y-m-d) of an instant. */
    public static function dateOf(DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new DateTimeZone(self::TIMEZONE))->format('Y-m-d');
    }
}
