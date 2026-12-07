<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\Product;
use App\Domain\PromotionResolver;
use App\Domain\Promotion;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PromotionResolverTest extends TestCase
{
    private const NOW = '2026-12-10 12:00:00+03:00';

    public function testPromotionOnOwnCategory(): void
    {
        self::assertSame(1, $this->resolve(['protein'], [CatalogFixture::promotion(1, 'protein', 15)])?->id);
    }

    public function testPromotionInheritedFromParent(): void
    {
        self::assertSame(1, $this->resolve(['isolate'], [CatalogFixture::promotion(1, 'protein', 15)])?->id);
    }

    public function testPromotionInheritedFromGrandparent(): void
    {
        self::assertSame(1, $this->resolve(['isolate'], [CatalogFixture::promotion(1, 'food', 7)])?->id);
    }

    public function testNoPromotionForUnrelatedCategory(): void
    {
        self::assertNull($this->resolve(['protein'], [CatalogFixture::promotion(1, 'apparel', 20)]));
    }

    public function testLargestPercentWinsAcrossLevelsAndCategories(): void
    {
        $promotions = [
            CatalogFixture::promotion(1, 'food', 7),
            CatalogFixture::promotion(2, 'protein', 15),
            CatalogFixture::promotion(3, 'apparel', 10),
        ];

        self::assertSame(2, $this->resolve(['isolate', 'apparel'], $promotions)?->id);
    }

    public function testTieGoesToLowestPromotionId(): void
    {
        $promotions = [
            CatalogFixture::promotion(5, 'protein', 10),
            CatalogFixture::promotion(3, 'food', 10),
            CatalogFixture::promotion(4, 'apparel', 10),
        ];

        self::assertSame(3, $this->resolve(['protein', 'apparel'], $promotions)?->id);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function moments(): iterable
    {
        yield 'day before start' => ['2026-11-30 23:59:59+03:00', false];
        yield 'start day 00:00' => ['2026-12-01 00:00:00+03:00', true];
        yield 'end day 23:59:59' => ['2026-12-31 23:59:59+03:00', true];
        yield 'day after end' => ['2027-01-01 00:00:00+03:00', false];
        yield 'UTC instant already Jan 1 in Moscow' => ['2026-12-31 21:00:00+00:00', false];
        yield 'UTC instant still Nov 30 in UTC but Dec 1 in Moscow' => ['2026-11-30 21:00:00+00:00', true];
    }

    #[DataProvider('moments')]
    public function testDatesAreInclusiveCalendarDaysInMoscowTime(string $now, bool $active): void
    {
        $promotion = CatalogFixture::promotion(1, 'protein', 15, '2026-12-01', '2026-12-31');

        self::assertSame($active, $this->resolve(['protein'], [$promotion], $now) !== null);
    }

    public function testHiddenCategoryGivesNoPromotion(): void
    {
        self::assertNull($this->resolve(['hidden'], [CatalogFixture::promotion(1, 'hidden', 50)]));
    }

    public function testVisibleChildOfHiddenParentGetsNothingFromEitherLevel(): void
    {
        $promotions = [
            CatalogFixture::promotion(1, 'hidden', 50),
            CatalogFixture::promotion(2, 'hidden-child', 30),
        ];

        self::assertNull($this->resolve(['hidden-child'], $promotions));
    }

    public function testProductInHiddenAndVisibleCategoryGetsVisiblePromotionOnly(): void
    {
        $promotions = [
            CatalogFixture::promotion(1, 'hidden', 50),
            CatalogFixture::promotion(2, 'apparel', 20),
        ];

        self::assertSame(2, $this->resolve(['hidden-child', 'apparel'], $promotions)?->id);
    }

    /**
     * @param list<string> $categoryIds
     * @param list<Promotion> $promotions
     */
    private function resolve(array $categoryIds, array $promotions, string $now = self::NOW): ?Promotion
    {
        $product = new Product('p', 'P', 1000, $categoryIds, 'food');
        $resolver = new PromotionResolver(CatalogFixture::catalog([$product], $promotions));

        return $resolver->bestFor($product, new DateTimeImmutable($now));
    }
}
