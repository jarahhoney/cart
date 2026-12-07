<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\Catalog;
use App\Domain\Category;
use App\Domain\LegalEntity;
use App\Domain\Product;
use App\Domain\PromoCode;
use App\Domain\Promotion;
use App\Domain\Settings;

/**
 * Small in-memory catalog for unit tests, independent of data/catalog.json.
 *
 * Legal entities: food (charges delivery by default), merch, gear.
 *
 * Categories:
 *   food -> protein -> isolate
 *   merch -> apparel
 *   hidden (hidden) -> hidden-child (visible itself)
 */
final class CatalogFixture
{
    public const CUSTOMER = 'c-1';

    /**
     * @param list<Product> $products
     * @param list<Promotion> $promotions
     * @param list<PromoCode> $promoCodes
     */
    public static function catalog(
        array $products = [],
        array $promotions = [],
        array $promoCodes = [],
        ?Settings $settings = null,
    ): Catalog {
        return new Catalog(
            [new LegalEntity('food', 'Food LLC'), new LegalEntity('merch', 'Merch LLC'), new LegalEntity('gear', 'Gear LLC')],
            [
                new Category('food', 'Food'),
                new Category('protein', 'Protein', 'food'),
                new Category('isolate', 'Isolate', 'protein'),
                new Category('merch', 'Merch'),
                new Category('apparel', 'Apparel', 'merch'),
                new Category('hidden', 'Hidden', null, true),
                new Category('hidden-child', 'Hidden child', 'hidden'),
            ],
            $products,
            $promotions,
            $promoCodes,
            [self::CUSTOMER],
            $settings ?? self::settings(),
        );
    }

    public static function settings(
        int $threshold = 5000,
        string $deliveryLegalEntityId = 'food',
    ): Settings {
        return new Settings(
            registeredCustomerDiscountPercent: 5,
            giftAndFreeDeliveryThreshold: $threshold,
            giftName: 'Water bottle',
            standardDeliveryCost: 350,
            expressDeliveryCost: 700,
            deliveryLegalEntityId: $deliveryLegalEntityId,
        );
    }

    /** @param list<string> $categoryIds */
    public static function product(
        string $id,
        int $price,
        array $categoryIds = ['food'],
        string $legalEntityId = 'food',
    ): Product {
        return new Product($id, ucfirst($id), $price, $categoryIds, $legalEntityId);
    }

    public static function promotion(
        int $id,
        string $categoryId,
        int $percent,
        string $startsOn = '2026-12-01',
        string $endsOn = '2026-12-31',
    ): Promotion {
        return new Promotion($id, "Promotion $id", $categoryId, $percent, $startsOn, $endsOn);
    }
}
