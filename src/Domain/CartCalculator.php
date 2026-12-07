<?php

declare(strict_types=1);

namespace App\Domain;

use App\Domain\Result\AppliedDiscount;
use App\Domain\Result\Calculation;
use App\Domain\Result\LineResult;
use DateTimeImmutable;

/**
 * Prices a cart. Discounts are applied to the unit price one after another,
 * each on the already reduced price, rounded to whole rubles half up:
 * category promotion, then registered customer discount.
 */
final class CartCalculator
{
    private readonly PromotionResolver $promotions;

    public function __construct(private readonly Catalog $catalog)
    {
        $this->promotions = new PromotionResolver($catalog);
    }

    public function calculate(Cart $cart, DateTimeImmutable $now): Calculation
    {
        $lines = [];
        foreach ($cart->lines as $cartLine) {
            $lines[] = $this->priceLine($cartLine, $cart->registeredCustomer, $now);
        }

        return new Calculation($now, $lines);
    }

    private function priceLine(CartLine $cartLine, bool $registeredCustomer, DateTimeImmutable $now): LineResult
    {
        $line = new LineResult($cartLine->product, $cartLine->quantity, [], $cartLine->product->price);

        $promotion = $this->promotions->bestFor($cartLine->product, $now);
        if ($promotion !== null) {
            $line = self::applyDiscount($line, AppliedDiscount::CATEGORY_PROMOTION, $promotion->name, $promotion->percent);
        }

        if ($registeredCustomer) {
            $percent = $this->catalog->settings()->registeredCustomerDiscountPercent;
            $line = self::applyDiscount($line, AppliedDiscount::REGISTERED_CUSTOMER, 'Registered buyer', $percent);
        }

        return $line;
    }

    /** Takes a percent off the unit price; the new price is rounded to whole rubles, half up. */
    private static function applyDiscount(LineResult $line, string $type, string $name, int $percent): LineResult
    {
        $reducedPrice = intdiv($line->unitPrice * (100 - $percent) + 50, 100);
        $discount = new AppliedDiscount($type, $name, $percent, $line->unitPrice - $reducedPrice);

        return new LineResult($line->product, $line->quantity, [...$line->discounts, $discount], $reducedPrice);
    }
}
