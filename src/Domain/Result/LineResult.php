<?php

declare(strict_types=1);

namespace App\Domain\Result;

use App\Domain\Product;

final readonly class LineResult
{
    /**
     * @param list<AppliedDiscount> $discounts in the order they were applied
     */
    public function __construct(
        public Product $product,
        public int $quantity,
        public array $discounts,
        public int $unitPrice,
    ) {
    }

    public function baseTotal(): int
    {
        return $this->product->price * $this->quantity;
    }

    public function total(): int
    {
        return $this->unitPrice * $this->quantity;
    }
}
