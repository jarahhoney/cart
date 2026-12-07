<?php

declare(strict_types=1);

namespace App\Domain\Result;

use DateTimeImmutable;

final readonly class Calculation
{
    /**
     * @param list<LineResult> $lines
     */
    public function __construct(
        public DateTimeImmutable $calculatedAt,
        public array $lines,
        /** Null when the request had no promo code. */
        public ?PromoCodeResult $promoCode = null,
    ) {
    }

    /** Goods at base prices. */
    public function subtotal(): int
    {
        return array_sum(array_map(fn (LineResult $line) => $line->baseTotal(), $this->lines));
    }

    /** Goods after all discounts, without delivery. */
    public function goodsTotal(): int
    {
        return array_sum(array_map(fn (LineResult $line) => $line->total(), $this->lines));
    }

    public function discountTotal(): int
    {
        return $this->subtotal() - $this->goodsTotal();
    }
}
