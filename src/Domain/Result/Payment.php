<?php

declare(strict_types=1);

namespace App\Domain\Result;

use App\Domain\LegalEntity;

/** What one legal entity charges the buyer. */
final readonly class Payment
{
    public function __construct(
        public LegalEntity $legalEntity,
        public int $goods,
        public int $delivery,
    ) {
    }

    public function amount(): int
    {
        return $this->goods + $this->delivery;
    }
}
