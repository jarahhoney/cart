<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\Cart;
use App\Domain\CartCalculator;
use App\Domain\CartLine;
use App\Domain\Catalog;
use App\Domain\DeliveryMethod;
use App\Domain\Result\AppliedDiscount;
use App\Domain\Result\Calculation;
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
}
