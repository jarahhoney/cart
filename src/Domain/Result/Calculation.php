<?php

declare(strict_types=1);

namespace App\Domain\Result;

use DateTimeImmutable;

final readonly class Calculation
{
    /**
     * @param list<LineResult> $lines
     * @param ?PromoCodeResult $promoCode null when the request had no promo code
     * @param ?string $gift name of the gift item, null when the cart does not qualify
     * @param list<Payment> $payments one per legal entity with goods in the cart
     */
    public function __construct(
        public DateTimeImmutable $calculatedAt,
        public array $lines,
        public ?PromoCodeResult $promoCode,
        public ?string $gift,
        public DeliveryResult $delivery,
        public array $payments,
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

    /** What the buyer pays: goods plus delivery, equal to the sum of payments. */
    public function total(): int
    {
        return $this->goodsTotal() + $this->delivery->cost;
    }
}
