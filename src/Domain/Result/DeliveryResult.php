<?php

declare(strict_types=1);

namespace App\Domain\Result;

use App\Domain\DeliveryMethod;

final readonly class DeliveryResult
{
    public function __construct(
        public DeliveryMethod $method,
        public int $baseCost,
        public int $cost,
    ) {
    }

    public function isFree(): bool
    {
        return $this->cost === 0;
    }
}
