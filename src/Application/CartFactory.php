<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Cart;
use App\Domain\CartLine;
use App\Domain\Catalog;
use App\Domain\DeliveryMethod;
use App\Domain\Product;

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
        $items = $this->itemList($items, $errors);

        $parsed = [];
        foreach ($items as $i => $item) {
            $parsedItem = $this->parseItem($i, $item, $errors);
            if ($parsedItem !== null) {
                $parsed[] = $parsedItem;
            }
        }

        return $this->buildLines(self::mergeRepeatedProducts($parsed), $errors);
    }

    /**
     * Checks the list as a whole, not its items.
     *
     * @param list<array{field: string, message: string}> $errors
     * @return list<mixed> the items, or an empty list when the list is invalid
     */
    private function itemList(mixed $items, array &$errors): array
    {
        if (!is_array($items) || !array_is_list($items) || $items === [] || count($items) > self::MAX_LINES) {
            $errors[] = self::error('items', sprintf('Must be a list of 1 to %d items.', self::MAX_LINES));

            return [];
        }

        return $items;
    }

    /**
     * Validates one item and resolves its product.
     *
     * @param list<array{field: string, message: string}> $errors
     * @return array{index: int, product: Product, quantity: int}|null null when the item is invalid
     */
    private function parseItem(int $index, mixed $item, array &$errors): ?array
    {
        if (!is_array($item)) {
            $errors[] = self::error("items[$index]", 'Must be an object.');

            return null;
        }

        $productId = $item['product_id'] ?? null;
        $quantity = $item['quantity'] ?? null;
        $product = null;

        if (!is_string($productId) || $productId === '') {
            $errors[] = self::error("items[$index].product_id", 'Must be a non-empty string.');
        } else {
            $product = $this->catalog->product($productId);
            if ($product === null) {
                $errors[] = self::error("items[$index].product_id", sprintf('Unknown product "%s".', $productId));
            }
        }

        if (!is_int($quantity) || $quantity < 1 || $quantity > self::MAX_QUANTITY) {
            $errors[] = self::error("items[$index].quantity", sprintf('Must be an integer from 1 to %d.', self::MAX_QUANTITY));
            $quantity = null;
        }

        if ($product === null || $quantity === null) {
            return null;
        }

        return ['index' => $index, 'product' => $product, 'quantity' => $quantity];
    }

    /**
     * Sums the quantities of items with the same product. The merged item
     * keeps the index of the first occurrence, for error reporting.
     *
     * @param list<array{index: int, product: Product, quantity: int}> $items
     * @return list<array{index: int, product: Product, quantity: int}>
     */
    private static function mergeRepeatedProducts(array $items): array
    {
        $merged = [];
        foreach ($items as $item) {
            $productId = $item['product']->id;
            if (isset($merged[$productId])) {
                $merged[$productId]['quantity'] += $item['quantity'];
            } else {
                $merged[$productId] = $item;
            }
        }

        return array_values($merged);
    }

    /**
     * Turns merged items into cart lines, rejecting a product whose total
     * quantity exceeds the limit.
     *
     * @param list<array{index: int, product: Product, quantity: int}> $items
     * @param list<array{field: string, message: string}> $errors
     * @return list<CartLine>
     */
    private function buildLines(array $items, array &$errors): array
    {
        $lines = [];
        foreach ($items as $item) {
            if ($item['quantity'] > self::MAX_QUANTITY) {
                $errors[] = self::error(
                    "items[{$item['index']}].quantity",
                    sprintf('Total quantity of "%s" must not exceed %d.', $item['product']->id, self::MAX_QUANTITY),
                );
                continue;
            }
            $lines[] = new CartLine($item['product'], $item['quantity']);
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
