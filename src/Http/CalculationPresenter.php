<?php

declare(strict_types=1);

namespace App\Http;

use App\Domain\Result\AppliedDiscount;
use App\Domain\Result\Calculation;
use App\Domain\Result\LineResult;
use App\Domain\Result\Payment;
use App\Domain\StoreCalendar;
use DateTimeZone;

final class CalculationPresenter
{
    /** @return array<string, mixed> */
    public static function present(Calculation $calculation): array
    {
        $promoCode = $calculation->promoCode;
        $delivery = $calculation->delivery;

        return [
            'calculated_at' => $calculation->calculatedAt
                ->setTimezone(new DateTimeZone(StoreCalendar::TIMEZONE))
                ->format(DATE_ATOM),
            'currency' => 'RUB',
            'lines' => array_map(self::line(...), $calculation->lines),
            'promo_code' => $promoCode === null ? null : [
                'code' => $promoCode->code,
                'applied' => $promoCode->applied,
                'percent' => $promoCode->percent,
                'reason' => $promoCode->reason,
            ],
            'subtotal' => $calculation->subtotal(),
            'discount_total' => $calculation->discountTotal(),
            'goods_total' => $calculation->goodsTotal(),
            'gift' => $calculation->gift === null ? null : ['name' => $calculation->gift, 'price' => 0],
            'delivery' => [
                'method' => $delivery->method->value,
                'base_cost' => $delivery->baseCost,
                'cost' => $delivery->cost,
                'free' => $delivery->isFree(),
            ],
            'total' => $calculation->total(),
            'payments' => array_map(self::payment(...), $calculation->payments),
        ];
    }

    /** @return array<string, mixed> */
    private static function line(LineResult $line): array
    {
        return [
            'product_id' => $line->product->id,
            'name' => $line->product->name,
            'legal_entity' => $line->product->legalEntityId,
            'quantity' => $line->quantity,
            'base_price' => $line->product->price,
            'discounts' => array_map(
                fn (AppliedDiscount $discount) => [
                    'type' => $discount->type,
                    'name' => $discount->name,
                    'percent' => $discount->percent,
                    'amount' => $discount->amount,
                ],
                $line->discounts,
            ),
            'unit_price' => $line->unitPrice,
            'total' => $line->total(),
        ];
    }

    /** @return array<string, mixed> */
    private static function payment(Payment $payment): array
    {
        return [
            'legal_entity' => ['id' => $payment->legalEntity->id, 'name' => $payment->legalEntity->name],
            'goods' => $payment->goods,
            'delivery' => $payment->delivery,
            'amount' => $payment->amount(),
        ];
    }
}
