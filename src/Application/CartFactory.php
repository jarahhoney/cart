<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Cart;
use App\Domain\CartLine;
use App\Domain\Catalog;
use App\Domain\DeliveryMethod;

/**
 * Turns a decoded request body into a Cart. Collects every field error and
 * throws them together.
 */
final class CartFactory
{
    public const MAX_LINES = 100;
    public const MAX_QUANTITY = 999;

    public function __construct(private readonly Catalog $catalog)
    {
    }

    /**
     * @param array<mixed> $payload decoded JSON object
     * @throws ValidationException
     */
    public function create(array $payload): Cart
    {
        $errors = [];

        $lines = $this->lines($payload['items'] ?? null, $errors);
        $registered = $this->isRegisteredCustomer($payload['customer_id'] ?? null, $errors);
        $promoCode = $this->promoCode($payload['promo_code'] ?? null, $errors);
        $deliveryMethod = $this->deliveryMethod($payload['delivery_method'] ?? null, $errors);

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return new Cart($lines, $registered, $promoCode, $deliveryMethod);
    }

    /**
     * Repeated products are merged into one line, quantities summed.
     *
     * @param list<array{field: string, message: string}> $errors
     * @return list<CartLine>
     */
    private function lines(mixed $items, array &$errors): array
    {
        if (!is_array($items) || !array_is_list($items) || $items === [] || count($items) > self::MAX_LINES) {
            $errors[] = self::error('items', sprintf('Must be a list of 1 to %d items.', self::MAX_LINES));

            return [];
        }

        $quantities = [];
        $firstIndex = [];
        foreach ($items as $i => $item) {
            if (!is_array($item)) {
                $errors[] = self::error("items[$i]", 'Must be an object.');
                continue;
            }

            $productId = $item['product_id'] ?? null;
            $quantity = $item['quantity'] ?? null;
            $valid = true;

            if (!is_string($productId) || $productId === '') {
                $errors[] = self::error("items[$i].product_id", 'Must be a non-empty string.');
                $valid = false;
            } elseif ($this->catalog->product($productId) === null) {
                $errors[] = self::error("items[$i].product_id", sprintf('Unknown product "%s".', $productId));
                $valid = false;
            }

            if (!is_int($quantity) || $quantity < 1 || $quantity > self::MAX_QUANTITY) {
                $errors[] = self::error("items[$i].quantity", sprintf('Must be an integer from 1 to %d.', self::MAX_QUANTITY));
                $valid = false;
            }

            if ($valid) {
                $firstIndex[$productId] ??= $i;
                $quantities[$productId] = ($quantities[$productId] ?? 0) + $quantity;
            }
        }

        $lines = [];
        foreach ($quantities as $productId => $quantity) {
            $productId = (string) $productId;
            if ($quantity > self::MAX_QUANTITY) {
                $errors[] = self::error(
                    "items[{$firstIndex[$productId]}].quantity",
                    sprintf('Total quantity of "%s" must not exceed %d.', $productId, self::MAX_QUANTITY),
                );
                continue;
            }
            $lines[] = new CartLine($this->catalog->product($productId), $quantity);
        }

        return $lines;
    }

    /** @param list<array{field: string, message: string}> $errors */
    private function isRegisteredCustomer(mixed $customerId, array &$errors): bool
    {
        if ($customerId === null) {
            return false;
        }
        if (!is_string($customerId)) {
            $errors[] = self::error('customer_id', 'Must be a string or null.');
        } elseif (!$this->catalog->hasCustomer($customerId)) {
            $errors[] = self::error('customer_id', 'Unknown customer.');
        }

        return true;
    }

    /** @param list<array{field: string, message: string}> $errors */
    private function promoCode(mixed $code, array &$errors): ?string
    {
        if ($code === null) {
            return null;
        }
        if (!is_string($code)) {
            $errors[] = self::error('promo_code', 'Must be a string or null.');

            return null;
        }
        $code = trim($code);

        return $code === '' ? null : $code;
    }

    /** @param list<array{field: string, message: string}> $errors */
    private function deliveryMethod(mixed $method, array &$errors): DeliveryMethod
    {
        if ($method === null) {
            return DeliveryMethod::Standard;
        }
        $deliveryMethod = is_string($method) ? DeliveryMethod::tryFrom($method) : null;
        if ($deliveryMethod === null) {
            $errors[] = self::error('delivery_method', 'Must be "standard" or "express".');

            return DeliveryMethod::Standard;
        }

        return $deliveryMethod;
    }

    /** @return array{field: string, message: string} */
    private static function error(string $field, string $message): array
    {
        return ['field' => $field, 'message' => $message];
    }
}
