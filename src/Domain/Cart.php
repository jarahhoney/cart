<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * A validated cart: products are resolved, the customer is known or absent.
 */
final readonly class Cart
{
    /**
     * @param list<CartLine> $lines one line per product
     * @param bool $registeredCustomer true when the request named a known customer
     * @param ?string $promoCode as entered (trimmed), null when none was sent
     */
    public function __construct(
        public array $lines,
        public bool $registeredCustomer = false,
        public ?string $promoCode = null,
        public DeliveryMethod $deliveryMethod = DeliveryMethod::Standard,
    ) {
    }
}
