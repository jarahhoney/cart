<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * A percentage discount on every product of a category (and its descendants)
 * during a period of calendar dates in store time, both ends inclusive.
 */
final readonly class Promotion
{
    public function __construct(
        public int $id,
        public string $name,
        public string $categoryId,
        public int $percent,
        public string $startsOn,
        public string $endsOn,
    ) {
    }

    /** @param string $date Y-m-d in store time; the format compares correctly as a string. */
    public function isActiveOn(string $date): bool
    {
        return $date >= $this->startsOn && $date <= $this->endsOn;
    }
}
