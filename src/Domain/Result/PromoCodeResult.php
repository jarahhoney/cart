<?php

declare(strict_types=1);

namespace App\Domain\Result;

final readonly class PromoCodeResult
{
    public const UNKNOWN = 'unknown';
    public const EXPIRED = 'expired';
    public const MIN_ORDER_AMOUNT_NOT_REACHED = 'min_order_amount_not_reached';

    private function __construct(
        public string $code,
        public bool $applied,
        public ?int $percent,
        public ?string $reason,
    ) {
    }

    public static function applied(string $code, int $percent): self
    {
        return new self($code, true, $percent, null);
    }

    public static function rejected(string $code, string $reason): self
    {
        return new self($code, false, null, $reason);
    }
}
