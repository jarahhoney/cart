<?php

declare(strict_types=1);

namespace App\Domain;

use App\Domain\Result\AppliedDiscount;
use App\Domain\Result\Calculation;
use App\Domain\Result\DeliveryResult;
use App\Domain\Result\LineResult;
use App\Domain\Result\Payment;
use App\Domain\Result\PromoCodeResult;
use DateTimeImmutable;

/**
 * Prices a cart. Discounts are applied to the unit price one after another,
 * each on the already reduced price, rounded to whole rubles half up:
 * category promotion, then registered customer discount, then promo code.
 *
 * The goods total after all discounts decides the gift and free standard
 * delivery. The amount is split into one payment per legal entity.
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

        $promoCode = $cart->promoCode === null ? null : $this->checkPromoCode($cart->promoCode, self::sum($lines), $now);
        if ($promoCode?->applied) {
            foreach ($lines as $i => $line) {
                $lines[$i] = self::applyDiscount($line, AppliedDiscount::PROMO_CODE, $promoCode->code, (int) $promoCode->percent);
            }
        }

        $settings = $this->catalog->settings();
        $goodsTotal = self::sum($lines);
        $qualifies = $goodsTotal >= $settings->giftAndFreeDeliveryThreshold;

        $baseCost = $settings->deliveryCost($cart->deliveryMethod);
        $freeDelivery = $qualifies && $cart->deliveryMethod === DeliveryMethod::Standard;
        $delivery = new DeliveryResult($cart->deliveryMethod, $baseCost, $freeDelivery ? 0 : $baseCost);

        return new Calculation(
            $now,
            $lines,
            $promoCode,
            $qualifies ? $settings->giftName : null,
            $delivery,
            $this->payments($lines, $delivery->cost),
        );
    }

    /**
     * @param int $amountBeforeCode goods after category and registered discounts, without delivery
     */
    private function checkPromoCode(string $enteredCode, int $amountBeforeCode, DateTimeImmutable $now): PromoCodeResult
    {
        $promoCode = $this->catalog->promoCode($enteredCode);
        $code = strtoupper($enteredCode);

        return match (true) {
            $promoCode === null => PromoCodeResult::rejected($code, PromoCodeResult::UNKNOWN),
            $promoCode->isExpiredOn(StoreCalendar::dateOf($now)) => PromoCodeResult::rejected($code, PromoCodeResult::EXPIRED),
            $amountBeforeCode < $promoCode->minOrderAmount => PromoCodeResult::rejected($code, PromoCodeResult::MIN_ORDER_AMOUNT_NOT_REACHED),
            default => PromoCodeResult::applied($promoCode->code, $promoCode->percent),
        };
    }

    /**
     * One payment per legal entity with goods, in order of first appearance.
     * Delivery goes to the delivery legal entity from settings; if it has no
     * goods in the cart, to the payment with the largest goods amount.
     *
     * @param list<LineResult> $lines
     * @return list<Payment>
     */
    private function payments(array $lines, int $deliveryCost): array
    {
        $goodsByEntity = [];
        foreach ($lines as $line) {
            $entityId = $line->product->legalEntityId;
            $goodsByEntity[$entityId] = ($goodsByEntity[$entityId] ?? 0) + $line->total();
        }

        $deliveryEntityId = $this->catalog->settings()->deliveryLegalEntityId;
        if ($goodsByEntity !== [] && !isset($goodsByEntity[$deliveryEntityId])) {
            $deliveryEntityId = (string) array_search(max($goodsByEntity), $goodsByEntity, true);
        }

        $payments = [];
        foreach ($goodsByEntity as $entityId => $goods) {
            $entityId = (string) $entityId;
            $payments[] = new Payment(
                $this->catalog->legalEntity($entityId),
                $goods,
                $entityId === $deliveryEntityId ? $deliveryCost : 0,
            );
        }

        return $payments;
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

    /** @param list<LineResult> $lines */
    private static function sum(array $lines): int
    {
        return array_sum(array_map(fn (LineResult $line) => $line->total(), $lines));
    }
}
