<?php

declare(strict_types=1);

namespace App\Domain;

final readonly class Settings
{
    public function __construct(
        public int $registeredCustomerDiscountPercent,
        /** Goods amount (after all discounts) from which the gift and free standard delivery apply. */
        public int $giftAndFreeDeliveryThreshold,
        public string $giftName,
        public int $standardDeliveryCost,
        public int $expressDeliveryCost,
        /** Legal entity that charges for delivery. */
        public string $deliveryLegalEntityId,
    ) {
    }

    public function deliveryCost(DeliveryMethod $method): int
    {
        return match ($method) {
            DeliveryMethod::Standard => $this->standardDeliveryCost,
            DeliveryMethod::Express => $this->expressDeliveryCost,
        };
    }
}
