<?php

declare(strict_types=1);

namespace App\Domain\Result;

final readonly class AppliedDiscount
{
    public const CATEGORY_PROMOTION = 'category_promotion';
    public const REGISTERED_CUSTOMER = 'registered_customer';
    public const PROMO_CODE = 'promo_code';

    /**
     * @param int $amount reduction of the unit price, in rubles
     */
    public function __construct(
        public string $type,
        public string $name,
        public int $percent,
        public int $amount,
    ) {
    }
}
