<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Infrastructure\JsonCatalogLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class JsonCatalogLoaderTest extends TestCase
{
    private const SHIPPED = __DIR__ . '/../../data/catalog.json';

    private ?string $tempFile = null;

    protected function tearDown(): void
    {
        if ($this->tempFile !== null) {
            unlink($this->tempFile);
        }
    }

    public function testLoadsShippedCatalog(): void
    {
        $catalog = (new JsonCatalogLoader())->load(self::SHIPPED);

        self::assertCount(9, $catalog->products());
        self::assertSame(2490, $catalog->product('whey-1kg')?->price);
        self::assertTrue($catalog->category('clearance')?->hidden);
        self::assertSame(15, $catalog->promoCode('big15')?->percent);
        self::assertTrue($catalog->hasCustomer('c-1001'));
        self::assertSame('nutrition', $catalog->settings()->deliveryLegalEntityId);
    }

    /** @return iterable<string, array{callable(array<mixed>): array<mixed>, string}> */
    public static function brokenCatalogs(): iterable
    {
        yield 'unknown parent category' => [
            function (array $d) { $d['categories'][1]['parent_id'] = 'nope'; return $d; },
            'category protein parent "nope" does not exist',
        ];
        yield 'unknown product category' => [
            function (array $d) { $d['products'][0]['category_ids'] = ['nope']; return $d; },
            'product whey-1kg category "nope" does not exist',
        ];
        yield 'unknown legal entity' => [
            function (array $d) { $d['products'][0]['legal_entity_id'] = 'nope'; return $d; },
            'product whey-1kg legal entity "nope" does not exist',
        ];
        yield 'percent out of range' => [
            function (array $d) { $d['promotions'][0]['percent'] = 100; return $d; },
            '"percent" of "1" must be an integer from 1 to 99',
        ];
        yield 'negative price' => [
            function (array $d) { $d['products'][0]['price'] = -1; return $d; },
            '"price" of "whey-1kg" must be a non-negative integer',
        ];
        yield 'invalid date' => [
            function (array $d) { $d['promo_codes'][0]['expires_on'] = '2027-02-30'; return $d; },
            '"expires_on" of "WELCOME10" must be a date in Y-m-d format',
        ];
        yield 'category cycle' => [
            function (array $d) { $d['categories'][0]['parent_id'] = 'protein'; return $d; },
            'has a cycle in its parents',
        ];
    }

    /** @param callable(array<mixed>): array<mixed> $break */
    #[DataProvider('brokenCatalogs')]
    public function testRejectsBrokenCatalog(callable $break, string $message): void
    {
        $data = json_decode((string) file_get_contents(self::SHIPPED), true);
        $this->tempFile = (string) tempnam(sys_get_temp_dir(), 'catalog');
        file_put_contents($this->tempFile, json_encode($break($data)));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        (new JsonCatalogLoader())->load($this->tempFile);
    }

    public function testRejectsInvalidJson(): void
    {
        $this->tempFile = (string) tempnam(sys_get_temp_dir(), 'catalog');
        file_put_contents($this->tempFile, '{oops');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid catalog');

        (new JsonCatalogLoader())->load($this->tempFile);
    }
}
