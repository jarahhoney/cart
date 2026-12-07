<?php

declare(strict_types=1);

namespace App\Http;

use App\Application\CartFactory;
use App\Application\Clock;
use App\Application\ValidationException;
use App\Domain\CartCalculator;
use App\Domain\Catalog;
use App\Domain\Product;
use JsonException;
use stdClass;
use Throwable;

/**
 * Routes a request to an action. Takes plain values and returns a Response,
 * so it can be tested without a web server.
 */
final class Kernel
{
    /** path => allowed method */
    private const ROUTES = [
        '/api/cart/calculate' => 'POST',
        '/api/products' => 'GET',
    ];

    public function __construct(
        private readonly Catalog $catalog,
        private readonly Clock $clock,
    ) {
    }

    public function handle(string $method, string $path, string $body): Response
    {
        try {
            $allowedMethod = self::ROUTES[$path] ?? null;
            if ($allowedMethod === null) {
                return Response::error(404, 'not_found', 'Not found.');
            }
            if ($method !== $allowedMethod) {
                return Response::error(405, 'method_not_allowed', 'Method not allowed.', [], ['Allow' => $allowedMethod]);
            }

            return match ($path) {
                '/api/cart/calculate' => $this->calculate($body),
                '/api/products' => $this->products(),
            };
        } catch (Throwable $e) {
            error_log((string) $e);

            return Response::internalError();
        }
    }

    private function calculate(string $body): Response
    {
        try {
            $isObject = json_decode($body, false, flags: JSON_THROW_ON_ERROR) instanceof stdClass;
        } catch (JsonException) {
            $isObject = false;
        }
        if (!$isObject) {
            return Response::error(400, 'invalid_json', 'Request body must be a JSON object.');
        }

        try {
            $cart = (new CartFactory($this->catalog))->create(json_decode($body, true));
        } catch (ValidationException $e) {
            return Response::error(422, 'validation_failed', $e->getMessage(), $e->errors);
        }

        $calculation = (new CartCalculator($this->catalog))->calculate($cart, $this->clock->now());

        return new Response(200, CalculationPresenter::present($calculation));
    }

    private function products(): Response
    {
        $products = array_map(
            fn (Product $product) => [
                'id' => $product->id,
                'name' => $product->name,
                'price' => $product->price,
                'category_ids' => $product->categoryIds,
                'legal_entity_id' => $product->legalEntityId,
            ],
            $this->catalog->products(),
        );

        return new Response(200, ['products' => $products]);
    }
}
