<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\Cart;
use App\Domain\CartCalculator;
use App\Domain\CartLine;
use App\Domain\Catalog;
use App\Domain\DeliveryMethod;
use App\Domain\Product;
use App\Domain\PromoCode;
use App\Domain\Promotion;
use App\Domain\Result\AppliedDiscount;
use App\Domain\Result\Calculation;
use App\Domain\Result\PromoCodeResult;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class CartCalculatorTest extends TestCase
{
    private const NOW = '2026-12-10 12:00:00+03:00';

    public function testGuestWithoutPromotionsPaysBasePrice(): void
    {
        $catalog = CatalogFixture::catalog([CatalogFixture::product('bar', 150)]);

        $result = $this->calculate($catalog, ['bar' => 3]);

        $line = $result->lines[0];
        self::assertSame([], $line->discounts);
        self::assertSame(150, $line->unitPrice);
        self::assertSame(450, $line->total());
        self::assertSame(450, $result->subtotal());
        self::assertSame(450, $result->goodsTotal());
        self::assertSame(0, $result->discountTotal());
    }

    public function testRegisteredCustomerGetsFivePercent(): void
    {
        $catalog = CatalogFixture::catalog([CatalogFixture::product('bar', 1000)]);

        $result = $this->calculate($catalog, ['bar' => 2], registered: true);

        self::assertEquals(
            [new AppliedDiscount(AppliedDiscount::REGISTERED_CUSTOMER, 'Registered buyer', 5, 50)],
            $result->lines[0]->discounts,
        );
        self::assertSame(950, $result->lines[0]->unitPrice);
        self::assertSame(100, $result->discountTotal());
    }

    public function testCategoryPromotionThenRegisteredDiscountEachOnReducedPrice(): void
    {
        $catalog = CatalogFixture::catalog(
            [CatalogFixture::product('whey', 2490, ['protein'])],
            [CatalogFixture::promotion(1, 'protein', 15)],
        );

        $line = $this->calculate($catalog, ['whey' => 2], registered: true)->lines[0];

        // 2490 -15% = 2116.5 -> 2117; 2117 -5% = 2011.15 -> 2011
        self::assertSame(
            [[AppliedDiscount::CATEGORY_PROMOTION, 15, 373], [AppliedDiscount::REGISTERED_CUSTOMER, 5, 106]],
            array_map(fn (AppliedDiscount $d) => [$d->type, $d->percent, $d->amount], $line->discounts),
        );
        self::assertSame(2011, $line->unitPrice);
        self::assertSame(4022, $line->total());
    }

    public function testRoundsHalfUpToWholeRubles(): void
    {
        $catalog = CatalogFixture::catalog([CatalogFixture::product('bar', 10)]);

        // 10 -5% = 9.5 -> 10
        self::assertSame(10, $this->calculate($catalog, ['bar' => 1], registered: true)->lines[0]->unitPrice);
    }

    public function testLinesKeepCartOrder(): void
    {
        $catalog = CatalogFixture::catalog([CatalogFixture::product('a', 100), CatalogFixture::product('b', 200)]);

        $result = $this->calculate($catalog, ['b' => 1, 'a' => 1]);

        self::assertSame(['b', 'a'], array_map(fn ($line) => $line->product->id, $result->lines));
        self::assertSame(300, $result->goodsTotal());
    }

    public function testAllThreeDiscountsStackInOrderWithRoundingAfterEachStep(): void
    {
        $catalog = CatalogFixture::catalog(
            [CatalogFixture::product('whey', 2490, ['protein'])],
            [CatalogFixture::promotion(1, 'protein', 15)],
            [new PromoCode('WELCOME10', 10, '2027-06-30')],
        );

        $result = $this->calculate($catalog, ['whey' => 2], registered: true, promoCode: 'welcome10');

        // 2490 -> -15% -> 2117 -> -5% -> 2011 -> -10% -> 1810
        $line = $result->lines[0];
        self::assertSame([373, 106, 201], array_map(fn (AppliedDiscount $d) => $d->amount, $line->discounts));
        self::assertSame(AppliedDiscount::PROMO_CODE, $line->discounts[2]->type);
        self::assertSame(1810, $line->unitPrice);
        self::assertSame(3620, $result->goodsTotal());
        self::assertSame(1360, $result->discountTotal());
        self::assertEquals(PromoCodeResult::applied('WELCOME10', 10), $result->promoCode);
    }

    public function testPromoCodeAppliesToEveryLine(): void
    {
        $catalog = $this->promoCatalog([CatalogFixture::product('a', 1000), CatalogFixture::product('b', 500, ['apparel'])]);

        $result = $this->calculate($catalog, ['a' => 1, 'b' => 1], promoCode: 'WELCOME10');

        self::assertSame([900, 450], array_map(fn ($line) => $line->unitPrice, $result->lines));
    }

    public function testNoPromoCodeGivesNullResult(): void
    {
        $result = $this->calculate($this->promoCatalog([CatalogFixture::product('a', 1000)]), ['a' => 1]);

        self::assertNull($result->promoCode);
    }

    public function testUnknownPromoCodeIsReportedAndCartStillCalculated(): void
    {
        $result = $this->calculate($this->promoCatalog([CatalogFixture::product('a', 1000)]), ['a' => 1], promoCode: 'nope');

        self::assertEquals(PromoCodeResult::rejected('NOPE', PromoCodeResult::UNKNOWN), $result->promoCode);
        self::assertSame(1000, $result->goodsTotal());
    }

    public function testExpiredPromoCodeIsNotApplied(): void
    {
        $result = $this->calculate(
            $this->promoCatalog([CatalogFixture::product('a', 1000)]),
            ['a' => 1],
            promoCode: 'LASTDAY',
            now: '2026-12-11 00:00:00+03:00',
        );

        self::assertEquals(PromoCodeResult::rejected('LASTDAY', PromoCodeResult::EXPIRED), $result->promoCode);
        self::assertSame(1000, $result->goodsTotal());
    }

    public function testPromoCodeIsValidThroughTheEndOfItsLastDayInMoscow(): void
    {
        $result = $this->calculate(
            $this->promoCatalog([CatalogFixture::product('a', 1000)]),
            ['a' => 1],
            promoCode: 'LASTDAY',
            now: '2026-12-10 20:59:59+00:00', // 23:59:59 in Moscow
        );

        self::assertTrue($result->promoCode?->applied);
    }

    public function testMinimumOrderReachedExactly(): void
    {
        $result = $this->calculate($this->promoCatalog([CatalogFixture::product('a', 2500)]), ['a' => 2], promoCode: 'BIG15');

        self::assertTrue($result->promoCode?->applied);
        self::assertSame(4250, $result->goodsTotal()); // the code itself may take the amount below the minimum
    }

    public function testMinimumOrderMissedByOneRuble(): void
    {
        $result = $this->calculate($this->promoCatalog([CatalogFixture::product('a', 4999)]), ['a' => 1], promoCode: 'BIG15');

        self::assertEquals(
            PromoCodeResult::rejected('BIG15', PromoCodeResult::MIN_ORDER_AMOUNT_NOT_REACHED),
            $result->promoCode,
        );
        self::assertSame(4999, $result->goodsTotal());
    }

    public function testMinimumOrderIsMeasuredAfterCategoryAndRegisteredDiscounts(): void
    {
        $catalog = $this->promoCatalog(
            [CatalogFixture::product('a', 5300)],
            [CatalogFixture::promotion(1, 'food', 5)],
        );

        // guest: 5300 -5% = 5035, reaches 5000
        self::assertTrue($this->calculate($catalog, ['a' => 1], promoCode: 'BIG15')->promoCode?->applied);
        // registered: 5035 -5% = 4783, below 5000
        self::assertFalse($this->calculate($catalog, ['a' => 1], registered: true, promoCode: 'BIG15')->promoCode?->applied);
    }

    /**
     * @param array<string, int> $quantities product id => quantity
     */
    private function calculate(
        Catalog $catalog,
        array $quantities,
        bool $registered = false,
        ?string $promoCode = null,
        DeliveryMethod $delivery = DeliveryMethod::Standard,
        string $now = self::NOW,
    ): Calculation {
        $lines = [];
        foreach ($quantities as $productId => $quantity) {
            $lines[] = new CartLine($catalog->product((string) $productId) ?? self::fail("No product $productId"), $quantity);
        }

        return (new CartCalculator($catalog))
            ->calculate(new Cart($lines, $registered, $promoCode, $delivery), new DateTimeImmutable($now));
    }

    /**
     * Codes: WELCOME10 (10%), BIG15 (15%, minimum 5000), LASTDAY (5%, last valid day 2026-12-10).
     *
     * @param list<Product> $products
     * @param list<Promotion> $promotions
     */
    private function promoCatalog(array $products, array $promotions = []): Catalog
    {
        return CatalogFixture::catalog($products, $promotions, [
            new PromoCode('WELCOME10', 10, '2027-06-30'),
            new PromoCode('BIG15', 15, '2027-06-30', 5000),
            new PromoCode('LASTDAY', 5, '2026-12-10'),
        ]);
    }
}
