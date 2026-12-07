<?php

declare(strict_types=1);

namespace App\Domain;

use InvalidArgumentException;

/**
 * Immutable in-memory catalog: products, categories, promotions, promo codes,
 * known customers and store settings.
 */
final class Catalog
{
    /** @var array<string, LegalEntity> */
    private array $legalEntities;
    /** @var array<string, Category> */
    private array $categories;
    /** @var array<string, Product> */
    private array $products;
    /** @var array<string, PromoCode> keyed by upper-case code */
    private array $promoCodes;
    /** @var array<string, true> */
    private array $customerIds;

    /**
     * @param list<LegalEntity> $legalEntities
     * @param list<Category> $categories
     * @param list<Product> $products
     * @param list<Promotion> $promotions
     * @param list<PromoCode> $promoCodes
     * @param list<string> $customerIds
     */
    public function __construct(
        array $legalEntities,
        array $categories,
        array $products,
        private readonly array $promotions,
        array $promoCodes,
        array $customerIds,
        private readonly Settings $settings,
    ) {
        $this->legalEntities = self::index($legalEntities, fn (LegalEntity $e) => $e->id);
        $this->categories = self::index($categories, fn (Category $c) => $c->id);
        $this->products = self::index($products, fn (Product $p) => $p->id);
        $this->promoCodes = self::index($promoCodes, fn (PromoCode $c) => strtoupper($c->code));
        $this->customerIds = array_fill_keys($customerIds, true);
    }

    public function product(string $id): ?Product
    {
        return $this->products[$id] ?? null;
    }

    /** @return list<Product> */
    public function products(): array
    {
        return array_values($this->products);
    }

    public function category(string $id): ?Category
    {
        return $this->categories[$id] ?? null;
    }

    public function legalEntity(string $id): ?LegalEntity
    {
        return $this->legalEntities[$id] ?? null;
    }

    /** @return list<Promotion> */
    public function promotions(): array
    {
        return $this->promotions;
    }

    /** Case-insensitive lookup. */
    public function promoCode(string $code): ?PromoCode
    {
        return $this->promoCodes[strtoupper($code)] ?? null;
    }

    public function hasCustomer(string $id): bool
    {
        return isset($this->customerIds[$id]);
    }

    public function settings(): Settings
    {
        return $this->settings;
    }

    /**
     * The category followed by its parent, grandparent and so on up to the root.
     *
     * @return list<Category>
     */
    public function categoryWithAncestors(string $categoryId): array
    {
        $chain = [];
        for ($category = $this->category($categoryId); $category !== null; $category = $this->parentOf($category)) {
            $chain[] = $category;
        }

        return $chain;
    }

    private function parentOf(Category $category): ?Category
    {
        return $category->parentId === null ? null : $this->category($category->parentId);
    }

    /**
     * @template T
     * @param list<T> $items
     * @param callable(T): string $key
     * @return array<string, T>
     */
    private static function index(array $items, callable $key): array
    {
        $indexed = [];
        foreach ($items as $item) {
            $id = $key($item);
            if (isset($indexed[$id])) {
                throw new InvalidArgumentException(sprintf('Duplicate id "%s".', $id));
            }
            $indexed[$id] = $item;
        }

        return $indexed;
    }
}
