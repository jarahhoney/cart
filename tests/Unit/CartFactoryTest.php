<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Application\CartFactory;
use App\Application\ValidationException;
use App\Domain\Cart;
use App\Domain\CartLine;
use App\Domain\DeliveryMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CartFactoryTest extends TestCase
{
    public function testMinimalGuestCart(): void
    {
        $cart = $this->create(['items' => [['product_id' => 'whey', 'quantity' => 2]]]);

        self::assertSame([['whey', 2]], self::describeLines($cart));
        self::assertFalse($cart->registeredCustomer);
        self::assertNull($cart->promoCode);
        self::assertSame(DeliveryMethod::Standard, $cart->deliveryMethod);
    }

    public function testFullCart(): void
    {
        $cart = $this->create([
            'items' => [['product_id' => 'whey', 'quantity' => 1], ['product_id' => 'cap', 'quantity' => 3]],
            'customer_id' => CatalogFixture::CUSTOMER,
            'promo_code' => '  welcome10 ',
            'delivery_method' => 'express',
        ]);

        self::assertSame([['whey', 1], ['cap', 3]], self::describeLines($cart));
        self::assertTrue($cart->registeredCustomer);
        self::assertSame('welcome10', $cart->promoCode);
        self::assertSame(DeliveryMethod::Express, $cart->deliveryMethod);
    }

    public function testNullOptionalFieldsMeanDefaults(): void
    {
        $cart = $this->create([
            'items' => [['product_id' => 'whey', 'quantity' => 1]],
            'customer_id' => null,
            'promo_code' => '   ',
            'delivery_method' => null,
        ]);

        self::assertFalse($cart->registeredCustomer);
        self::assertNull($cart->promoCode);
        self::assertSame(DeliveryMethod::Standard, $cart->deliveryMethod);
    }

    public function testRepeatedProductsAreMerged(): void
    {
        $cart = $this->create(['items' => [
            ['product_id' => 'whey', 'quantity' => 2],
            ['product_id' => 'cap', 'quantity' => 1],
            ['product_id' => 'whey', 'quantity' => 3],
        ]]);

        self::assertSame([['whey', 5], ['cap', 1]], self::describeLines($cart));
    }

    public function testMergedQuantityIsRangeChecked(): void
    {
        $this->assertErrors(
            ['items' => [['product_id' => 'whey', 'quantity' => 500], ['product_id' => 'whey', 'quantity' => 500]]],
            [['items[0].quantity', 'Total quantity of "whey" must not exceed 999.']],
        );
    }

    /** @return iterable<string, array{array<mixed>, list<array{string, string}>}> */
    public static function invalidPayloads(): iterable
    {
        $item = ['product_id' => 'whey', 'quantity' => 1];
        $itemsError = ['items', 'Must be a list of 1 to 100 items.'];

        yield 'items missing' => [[], [$itemsError]];
        yield 'items empty' => [['items' => []], [$itemsError]];
        yield 'items not a list' => [['items' => ['a' => $item]], [$itemsError]];
        yield 'too many items' => [['items' => array_fill(0, 101, $item)], [$itemsError]];
        yield 'item not an object' => [['items' => ['whey']], [['items[0]', 'Must be an object.']]];
        yield 'product id missing' => [
            ['items' => [['quantity' => 1]]],
            [['items[0].product_id', 'Must be a non-empty string.']],
        ];
        yield 'product id not a string' => [
            ['items' => [['product_id' => 5, 'quantity' => 1]]],
            [['items[0].product_id', 'Must be a non-empty string.']],
        ];
        yield 'unknown product' => [
            ['items' => [['product_id' => 'nope', 'quantity' => 1]]],
            [['items[0].product_id', 'Unknown product "nope".']],
        ];
        foreach (['zero' => 0, 'negative' => -1, 'too big' => 1000, 'float' => 1.5, 'string' => '2', 'missing' => null] as $name => $quantity) {
            yield "quantity $name" => [
                ['items' => [['product_id' => 'whey', 'quantity' => $quantity]]],
                [['items[0].quantity', 'Must be an integer from 1 to 999.']],
            ];
        }
        yield 'customer id not a string' => [['items' => [$item], 'customer_id' => 1001], [['customer_id', 'Must be a string or null.']]];
        yield 'unknown customer' => [['items' => [$item], 'customer_id' => 'c-404'], [['customer_id', 'Unknown customer.']]];
        yield 'promo code not a string' => [['items' => [$item], 'promo_code' => 10], [['promo_code', 'Must be a string or null.']]];
        yield 'unknown delivery method' => [
            ['items' => [$item], 'delivery_method' => 'drone'],
            [['delivery_method', 'Must be "standard" or "express".']],
        ];
    }

    /**
     * @param array<mixed> $payload
     * @param list<array{string, string}> $expected
     */
    #[DataProvider('invalidPayloads')]
    public function testRejectsInvalidField(array $payload, array $expected): void
    {
        $this->assertErrors($payload, $expected);
    }

    public function testCollectsAllErrorsAtOnce(): void
    {
        $this->assertErrors(
            [
                'items' => [
                    ['product_id' => 'whey', 'quantity' => 1],
                    ['product_id' => 'nope', 'quantity' => 0],
                ],
                'customer_id' => 'c-404',
                'delivery_method' => 'drone',
            ],
            [
                ['items[1].product_id', 'Unknown product "nope".'],
                ['items[1].quantity', 'Must be an integer from 1 to 999.'],
                ['customer_id', 'Unknown customer.'],
                ['delivery_method', 'Must be "standard" or "express".'],
            ],
        );
    }

    /** @param array<mixed> $payload */
    private function create(array $payload): Cart
    {
        $catalog = CatalogFixture::catalog([CatalogFixture::product('whey', 2490), CatalogFixture::product('cap', 990)]);

        return (new CartFactory($catalog))->create($payload);
    }

    /**
     * @param array<mixed> $payload
     * @param list<array{string, string}> $expected field, message
     */
    private function assertErrors(array $payload, array $expected): void
    {
        try {
            $this->create($payload);
            self::fail('Expected a validation error.');
        } catch (ValidationException $e) {
            self::assertSame($expected, array_map(fn (array $error) => [$error['field'], $error['message']], $e->errors));
        }
    }

    /** @return list<array{string, int}> */
    private static function describeLines(Cart $cart): array
    {
        return array_map(fn (CartLine $line) => [$line->product->id, $line->quantity], $cart->lines);
    }
}
