<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Application\Clock;
use App\Application\FixedClock;
use App\Http\Kernel;
use App\Http\Response;
use App\Infrastructure\JsonCatalogLoader;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * End to end through the kernel with the shipped catalog, no web server.
 */
final class KernelTest extends TestCase
{
    public function testCalculatesCartFromThePlanExample(): void
    {
        $response = $this->post([
            'items' => [['product_id' => 'whey-1kg', 'quantity' => 2]],
            'customer_id' => 'c-1001',
            'promo_code' => ' welcome10 ',
            'delivery_method' => 'standard',
        ]);

        self::assertSame(200, $response->status);
        self::assertSame([
            'calculated_at' => '2026-12-10T12:00:00+03:00',
            'currency' => 'RUB',
            'lines' => [[
                'product_id' => 'whey-1kg',
                'name' => 'Whey protein 1 kg',
                'legal_entity' => 'nutrition',
                'quantity' => 2,
                'base_price' => 2490,
                'discounts' => [
                    ['type' => 'category_promotion', 'name' => 'New Year protein sale', 'percent' => 15, 'amount' => 373],
                    ['type' => 'registered_customer', 'name' => 'Registered buyer', 'percent' => 5, 'amount' => 106],
                    ['type' => 'promo_code', 'name' => 'WELCOME10', 'percent' => 10, 'amount' => 201],
                ],
                'unit_price' => 1810,
                'total' => 3620,
            ]],
            'promo_code' => ['code' => 'WELCOME10', 'applied' => true, 'percent' => 10, 'reason' => null],
            'subtotal' => 4980,
            'discount_total' => 1360,
            'goods_total' => 3620,
            'gift' => null,
            'delivery' => ['method' => 'standard', 'base_cost' => 350, 'cost' => 350, 'free' => false],
            'total' => 3970,
            'payments' => [[
                'legal_entity' => ['id' => 'nutrition', 'name' => 'Atlas Nutrition LLC'],
                'goods' => 3620,
                'delivery' => 350,
                'amount' => 3970,
            ]],
        ], $response->body);
    }

    public function testMixedCartWithGiftAndTwoPayments(): void
    {
        $response = $this->post([
            'items' => [
                ['product_id' => 'hoodie', 'quantity' => 1],
                ['product_id' => 'whey-1kg', 'quantity' => 1],
                ['product_id' => 'tank-top', 'quantity' => 1],
            ],
            'promo_code' => 'SUMMER20',
        ]);

        $body = $response->body;
        self::assertSame(200, $response->status);
        // hoodie: apparel 20% beats hidden clearance 50%; tank top: only hidden category, no promotion
        self::assertSame([3192, 2117, 790], array_column($body['lines'], 'unit_price'));
        self::assertSame(['code' => 'SUMMER20', 'applied' => false, 'percent' => null, 'reason' => 'expired'], $body['promo_code']);
        self::assertSame(6099, $body['goods_total']);
        self::assertSame(['name' => 'Branded water bottle', 'price' => 0], $body['gift']);
        self::assertTrue($body['delivery']['free']);
        self::assertSame([3982, 2117], array_column($body['payments'], 'amount'));
        self::assertSame(6099, $body['total']);
    }

    public function testListsProducts(): void
    {
        $response = $this->kernel()->handle('GET', '/api/products', '');

        self::assertSame(200, $response->status);
        self::assertCount(9, $response->body['products']);
        self::assertSame(
            ['id' => 'whey-1kg', 'name' => 'Whey protein 1 kg', 'price' => 2490, 'category_ids' => ['protein'], 'legal_entity_id' => 'nutrition'],
            $response->body['products'][0],
        );
    }

    /** @return iterable<string, array{string}> */
    public static function notJsonObjects(): iterable
    {
        yield 'empty' => [''];
        yield 'broken' => ['{"items": '];
        yield 'list' => ['[1, 2]'];
        yield 'string' => ['"cart"'];
    }

    #[DataProvider('notJsonObjects')]
    public function testRejectsBodyThatIsNotAJsonObject(string $body): void
    {
        $response = $this->kernel()->handle('POST', '/api/cart/calculate', $body);

        self::assertSame(400, $response->status);
        self::assertSame('invalid_json', $response->body['error']['code']);
    }

    public function testUnknownPathIsNotFound(): void
    {
        $response = $this->kernel()->handle('GET', '/api/nope', '');

        self::assertSame(404, $response->status);
        self::assertSame(['code' => 'not_found', 'message' => 'Not found.', 'details' => []], $response->body['error']);
    }

    public function testWrongMethodIsNotAllowed(): void
    {
        $response = $this->kernel()->handle('GET', '/api/cart/calculate', '');

        self::assertSame(405, $response->status);
        self::assertSame('method_not_allowed', $response->body['error']['code']);
        self::assertSame(['Allow' => 'POST'], $response->headers);
    }

    public function testValidationErrorsAreReportedTogether(): void
    {
        $response = $this->post([
            'items' => [['product_id' => 'nope', 'quantity' => 1]],
            'customer_id' => 'c-404',
        ]);

        self::assertSame(422, $response->status);
        self::assertSame('validation_failed', $response->body['error']['code']);
        self::assertSame(
            [
                ['field' => 'items[0].product_id', 'message' => 'Unknown product "nope".'],
                ['field' => 'customer_id', 'message' => 'Unknown customer.'],
            ],
            $response->body['error']['details'],
        );
    }

    public function testUnexpectedFailureIsInternalErrorWithoutDetails(): void
    {
        $brokenClock = new class implements Clock {
            public function now(): DateTimeImmutable
            {
                throw new RuntimeException('secret internals');
            }
        };
        $kernel = new Kernel((new JsonCatalogLoader())->load(__DIR__ . '/../../data/catalog.json'), $brokenClock);

        $logged = ini_set('error_log', '/dev/null');
        try {
            $response = $kernel->handle('POST', '/api/cart/calculate', '{"items": [{"product_id": "cap", "quantity": 1}]}');
        } finally {
            ini_set('error_log', (string) $logged);
        }

        self::assertSame(500, $response->status);
        self::assertSame(['code' => 'internal_error', 'message' => 'Internal server error.', 'details' => []], $response->body['error']);
    }

    /** @param array<mixed> $payload */
    private function post(array $payload): Response
    {
        return $this->kernel()->handle('POST', '/api/cart/calculate', (string) json_encode($payload));
    }

    private function kernel(): Kernel
    {
        return new Kernel(
            (new JsonCatalogLoader())->load(__DIR__ . '/../../data/catalog.json'),
            FixedClock::at('2026-12-10 12:00'),
        );
    }
}
