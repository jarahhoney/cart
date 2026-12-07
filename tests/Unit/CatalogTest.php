<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\Category;
use App\Domain\PromoCode;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CatalogTest extends TestCase
{
    public function testFindsProductsByIdAndListsThemInOrder(): void
    {
        $catalog = CatalogFixture::catalog([
            CatalogFixture::product('whey', 2490),
            CatalogFixture::product('cap', 990),
        ]);

        self::assertSame(2490, $catalog->product('whey')?->price);
        self::assertNull($catalog->product('missing'));
        self::assertSame(['whey', 'cap'], array_map(fn ($p) => $p->id, $catalog->products()));
    }

    public function testPromoCodeLookupIsCaseInsensitive(): void
    {
        $catalog = CatalogFixture::catalog(promoCodes: [new PromoCode('WELCOME10', 10, '2027-06-30')]);

        self::assertSame(10, $catalog->promoCode('welcome10')?->percent);
        self::assertNull($catalog->promoCode('nope'));
    }

    public function testKnowsCustomers(): void
    {
        $catalog = CatalogFixture::catalog();

        self::assertTrue($catalog->hasCustomer(CatalogFixture::CUSTOMER));
        self::assertFalse($catalog->hasCustomer('c-unknown'));
    }

    public function testReturnsCategoryWithAncestorsUpToRoot(): void
    {
        $chain = CatalogFixture::catalog()->categoryWithAncestors('isolate');

        self::assertSame(['isolate', 'protein', 'food'], array_map(fn (Category $c) => $c->id, $chain));
    }

    public function testRejectsDuplicateIds(): void
    {
        $this->expectException(InvalidArgumentException::class);

        CatalogFixture::catalog([CatalogFixture::product('whey', 1), CatalogFixture::product('whey', 2)]);
    }
}
