<?php

declare(strict_types=1);

namespace App\Infrastructure;

use App\Domain\Catalog;
use App\Domain\Category;
use App\Domain\LegalEntity;
use App\Domain\Product;
use App\Domain\PromoCode;
use App\Domain\Promotion;
use App\Domain\Settings;
use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * Reads data/catalog.json into a Catalog and checks it: field types, ids that
 * must point somewhere, percents 1-99, non-negative prices, no category cycles.
 */
final class JsonCatalogLoader
{
    public function load(string $path): Catalog
    {
        $json = is_readable($path) ? file_get_contents($path) : false;
        if ($json === false) {
            throw new RuntimeException("Catalog file $path cannot be read.");
        }

        try {
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($data)) {
                throw new InvalidArgumentException('the root must be an object');
            }

            return $this->build($data);
        } catch (JsonException | InvalidArgumentException $e) {
            throw new RuntimeException("Invalid catalog $path: {$e->getMessage()}", 0, $e);
        }
    }

    /** @param array<mixed> $data */
    private function build(array $data): Catalog
    {
        $legalEntities = array_map(
            fn (array $row) => new LegalEntity(self::string($row, 'id'), self::string($row, 'name')),
            self::list($data, 'legal_entities'),
        );
        $legalEntityIds = array_map(fn (LegalEntity $e) => $e->id, $legalEntities);

        $categories = array_map(
            fn (array $row) => new Category(
                self::string($row, 'id'),
                self::string($row, 'name'),
                self::nullableString($row, 'parent_id'),
                self::bool($row, 'hidden'),
            ),
            self::list($data, 'categories'),
        );
        $categoryIds = array_map(fn (Category $c) => $c->id, $categories);
        foreach ($categories as $category) {
            if ($category->parentId !== null) {
                self::reference($category->parentId, $categoryIds, "category {$category->id} parent");
            }
        }
        self::assertNoCycles($categories);

        $products = array_map(
            function (array $row) use ($categoryIds, $legalEntityIds): Product {
                $product = new Product(
                    self::string($row, 'id'),
                    self::string($row, 'name'),
                    self::nonNegativeInt($row, 'price'),
                    self::stringList($row, 'category_ids'),
                    self::string($row, 'legal_entity_id'),
                );
                foreach ($product->categoryIds as $categoryId) {
                    self::reference($categoryId, $categoryIds, "product {$product->id} category");
                }
                self::reference($product->legalEntityId, $legalEntityIds, "product {$product->id} legal entity");

                return $product;
            },
            self::list($data, 'products'),
        );

        $promotions = array_map(
            function (array $row) use ($categoryIds): Promotion {
                $promotion = new Promotion(
                    self::nonNegativeInt($row, 'id'),
                    self::string($row, 'name'),
                    self::string($row, 'category_id'),
                    self::percent($row, 'percent'),
                    self::date($row, 'starts_on'),
                    self::date($row, 'ends_on'),
                );
                self::reference($promotion->categoryId, $categoryIds, "promotion {$promotion->id} category");

                return $promotion;
            },
            self::list($data, 'promotions'),
        );

        $promoCodes = array_map(
            fn (array $row) => new PromoCode(
                strtoupper(self::string($row, 'code')),
                self::percent($row, 'percent'),
                self::date($row, 'expires_on'),
                self::nonNegativeInt($row, 'min_order_amount'),
            ),
            self::list($data, 'promo_codes'),
        );

        $customerIds = array_map(fn (array $row) => self::string($row, 'id'), self::list($data, 'customers'));

        $row = self::object($data, 'settings');
        $deliveryCosts = self::object($row, 'delivery_costs');
        $settings = new Settings(
            self::percent($row, 'registered_customer_discount_percent'),
            self::nonNegativeInt($row, 'gift_and_free_delivery_threshold'),
            self::string($row, 'gift_name'),
            self::nonNegativeInt($deliveryCosts, 'standard'),
            self::nonNegativeInt($deliveryCosts, 'express'),
            self::string($row, 'delivery_legal_entity_id'),
        );
        self::reference($settings->deliveryLegalEntityId, $legalEntityIds, 'settings delivery legal entity');

        return new Catalog($legalEntities, $categories, $products, $promotions, $promoCodes, $customerIds, $settings);
    }

    /** @param list<Category> $categories parents already known to exist */
    private static function assertNoCycles(array $categories): void
    {
        $parents = [];
        foreach ($categories as $category) {
            $parents[$category->id] = $category->parentId;
        }
        foreach (array_keys($parents) as $id) {
            $seen = [];
            for ($current = $id; $current !== null; $current = $parents[$current]) {
                if (isset($seen[$current])) {
                    throw new InvalidArgumentException("category $id has a cycle in its parents");
                }
                $seen[$current] = true;
            }
        }
    }

    /** @param list<string> $known */
    private static function reference(string $id, array $known, string $what): void
    {
        if (!in_array($id, $known, true)) {
            throw new InvalidArgumentException("$what \"$id\" does not exist");
        }
    }

    /**
     * @param array<mixed> $row
     * @return list<array<mixed>>
     */
    private static function list(array $row, string $key): array
    {
        $value = $row[$key] ?? null;
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException("\"$key\" must be a list");
        }
        foreach ($value as $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException("\"$key\" must contain objects");
            }
        }

        return $value;
    }

    /**
     * @param array<mixed> $row
     * @return array<mixed>
     */
    private static function object(array $row, string $key): array
    {
        $value = $row[$key] ?? null;
        if (!is_array($value)) {
            throw new InvalidArgumentException("\"$key\" must be an object");
        }

        return $value;
    }

    /** @param array<mixed> $row */
    private static function string(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException(self::describe($row, $key, 'a non-empty string'));
        }

        return $value;
    }

    /** @param array<mixed> $row */
    private static function nullableString(array $row, string $key): ?string
    {
        return ($row[$key] ?? null) === null ? null : self::string($row, $key);
    }

    /**
     * @param array<mixed> $row
     * @return list<string>
     */
    private static function stringList(array $row, string $key): array
    {
        $value = $row[$key] ?? null;
        if (!is_array($value) || !array_is_list($value) || $value === []
            || array_filter($value, fn ($item) => !is_string($item)) !== []
        ) {
            throw new InvalidArgumentException(self::describe($row, $key, 'a non-empty list of strings'));
        }

        return $value;
    }

    /** @param array<mixed> $row */
    private static function bool(array $row, string $key): bool
    {
        $value = $row[$key] ?? false;
        if (!is_bool($value)) {
            throw new InvalidArgumentException(self::describe($row, $key, 'true or false'));
        }

        return $value;
    }

    /** @param array<mixed> $row */
    private static function nonNegativeInt(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (!is_int($value) || $value < 0) {
            throw new InvalidArgumentException(self::describe($row, $key, 'a non-negative integer'));
        }

        return $value;
    }

    /** @param array<mixed> $row */
    private static function percent(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (!is_int($value) || $value < 1 || $value > 99) {
            throw new InvalidArgumentException(self::describe($row, $key, 'an integer from 1 to 99'));
        }

        return $value;
    }

    /** @param array<mixed> $row */
    private static function date(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value) || DateTimeImmutable::createFromFormat('!Y-m-d', $value)?->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException(self::describe($row, $key, 'a date in Y-m-d format'));
        }

        return $value;
    }

    /** @param array<mixed> $row */
    private static function describe(array $row, string $key, string $expected): string
    {
        $owner = $row['id'] ?? $row['code'] ?? null;
        $of = is_scalar($owner) ? " of \"$owner\"" : '';

        return "\"$key\"$of must be $expected";
    }
}
