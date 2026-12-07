<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;

/**
 * Picks the one category promotion a product gets.
 *
 * A promotion on a category covers all its descendants. A category that is
 * hidden, or has a hidden ancestor, gives the product no promotion at all.
 * Among the remaining active promotions the largest percent wins; on a tie
 * the lowest promotion id.
 */
final class PromotionResolver
{
    public function __construct(private readonly Catalog $catalog)
    {
    }

    public function bestFor(Product $product, DateTimeImmutable $now): ?Promotion
    {
        $today = StoreCalendar::dateOf($now);
        $reachable = $this->visibleCategoryIds($product);

        $best = null;
        foreach ($this->catalog->promotions() as $promotion) {
            if (!isset($reachable[$promotion->categoryId]) || !$promotion->isActiveOn($today)) {
                continue;
            }
            if ($best === null
                || $promotion->percent > $best->percent
                || ($promotion->percent === $best->percent && $promotion->id < $best->id)
            ) {
                $best = $promotion;
            }
        }

        return $best;
    }

    /**
     * Ids of the product's categories and their ancestors, skipping every
     * chain that contains a hidden category.
     *
     * @return array<string, true>
     */
    private function visibleCategoryIds(Product $product): array
    {
        $ids = [];
        foreach ($product->categoryIds as $categoryId) {
            $chain = $this->catalog->categoryWithAncestors($categoryId);
            foreach ($chain as $category) {
                if ($category->hidden) {
                    continue 2;
                }
            }
            foreach ($chain as $category) {
                $ids[$category->id] = true;
            }
        }

        return $ids;
    }
}
