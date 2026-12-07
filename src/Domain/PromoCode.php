<?php

declare(strict_types=1);

namespace App\Domain;

final readonly class PromoCode
{
    /**
     * @param string $code upper case
     * @param string $expiresOn Y-m-d in store time, the last day the code is valid
     * @param int $minOrderAmount goods amount before the code, 0 for no minimum
     */
    public function __construct(
        public string $code,
        public int $percent,
        public string $expiresOn,
        public int $minOrderAmount = 0,
    ) {
    }

    public function isExpiredOn(string $date): bool
    {
        return $date > $this->expiresOn;
    }
}
