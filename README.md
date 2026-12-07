# Cart calculation service

An HTTP API that takes a shopping cart and returns its calculation: the price of
each line with the discounts applied, the gift, delivery, the total and the
amount each legal entity charges. A small Vue page in front of it shows the
cart. PHP 8.2+, no framework, catalog in `data/catalog.json`. The design and
every rule interpretation are fixed in [`docs/PLAN.md`](docs/PLAN.md).

## Run

Requirements: PHP 8.2+ with `ext-json`, Composer.

```bash
composer install
php -S 127.0.0.1:8080 -t public public/index.php
vendor/bin/phpunit            # unit + functional tests, no web server needed
```

Time comes from the server clock in `Europe/Moscow`. The demo promotions have
fixed dates, so set `APP_NOW` (read as Moscow time) to get the results shown
below:

```bash
APP_NOW="2026-12-10 12:00" php -S 127.0.0.1:8080 -t public public/index.php
```

### Docker

Without a local PHP install:

```bash
docker compose up --build                              # http://127.0.0.1:8080/
docker compose run --rm app vendor/bin/phpunit         # tests
APP_NOW="2026-12-10 12:00" docker compose up --build   # pinned clock
```

The image runs PHP's built-in server, which is enough for a demo. Production
would use php-fpm behind nginx.

### Cart page

With the server running, open <http://127.0.0.1:8080/>:

- Add products and change quantities, the buyer (guest or a demo registered
  customer), the promo code and the delivery method.
- After each change the page posts the cart to `/api/cart/calculate`. It
  shows the discounts on each line, the promo code status, gift, delivery,
  total and the payment per legal entity.
- The page computes nothing itself: every number comes from the API.

The page is `public/index.html`, `public/app.js` and `public/style.css`, with
Vue 3 vendored in `public/vendor/`. There is no build step and no Node, so
the same `php -S` server serves it. With more time it would be a Vite (or
Nuxt) app with single-file components.

### Examples

The examples below are real output from the server started with
`APP_NOW="2026-12-10 12:00"`.

**Example 1: a registered buyer with a promo code.** Three discounts stack:
2490 → −15% → 2117 → −5% → 2011 → −10% → 1810.

```bash
curl -s -X POST http://127.0.0.1:8080/api/cart/calculate -H 'Content-Type: application/json' \
  -d '{"items":[{"product_id":"whey-1kg","quantity":2}],"customer_id":"c-1001","promo_code":"welcome10","delivery_method":"standard"}'
```

```json
{
    "calculated_at": "2026-12-10T12:00:00+03:00",
    "currency": "RUB",
    "lines": [
        {
            "product_id": "whey-1kg",
            "name": "Whey protein 1 kg",
            "legal_entity": "nutrition",
            "quantity": 2,
            "base_price": 2490,
            "discounts": [
                {
                    "type": "category_promotion",
                    "name": "New Year protein sale",
                    "percent": 15,
                    "amount": 373
                },
                {
                    "type": "registered_customer",
                    "name": "Registered buyer",
                    "percent": 5,
                    "amount": 106
                },
                {
                    "type": "promo_code",
                    "name": "WELCOME10",
                    "percent": 10,
                    "amount": 201
                }
            ],
            "unit_price": 1810,
            "total": 3620
        }
    ],
    "promo_code": {
        "code": "WELCOME10",
        "applied": true,
        "percent": 10,
        "reason": null
    },
    "subtotal": 4980,
    "discount_total": 1360,
    "goods_total": 3620,
    "gift": null,
    "delivery": {
        "method": "standard",
        "base_cost": 350,
        "cost": 350,
        "free": false
    },
    "total": 3970,
    "payments": [
        {
            "legal_entity": {
                "id": "nutrition",
                "name": "Atlas Nutrition LLC"
            },
            "goods": 3620,
            "delivery": 350,
            "amount": 3970
        }
    ]
}
```

**Example 2: a guest with two legal entities, a gift and free delivery.**
- The hoodie gets the visible 20% apparel promotion, not the hidden 50%
  clearance one.
- The tank top is only in a hidden category, so it gets no promotion.
- The promo code has expired, but the cart is still calculated.

```bash
curl -s -X POST http://127.0.0.1:8080/api/cart/calculate -H 'Content-Type: application/json' \
  -d '{"items":[{"product_id":"hoodie","quantity":1},{"product_id":"whey-1kg","quantity":1},{"product_id":"tank-top","quantity":1}],"promo_code":"SUMMER20"}'
```

```json
{
    "calculated_at": "2026-12-10T12:00:00+03:00",
    "currency": "RUB",
    "lines": [
        {
            "product_id": "hoodie",
            "name": "Hoodie",
            "legal_entity": "merch",
            "quantity": 1,
            "base_price": 3990,
            "discounts": [
                {
                    "type": "category_promotion",
                    "name": "Winter apparel",
                    "percent": 20,
                    "amount": 798
                }
            ],
            "unit_price": 3192,
            "total": 3192
        },
        {
            "product_id": "whey-1kg",
            "name": "Whey protein 1 kg",
            "legal_entity": "nutrition",
            "quantity": 1,
            "base_price": 2490,
            "discounts": [
                {
                    "type": "category_promotion",
                    "name": "New Year protein sale",
                    "percent": 15,
                    "amount": 373
                }
            ],
            "unit_price": 2117,
            "total": 2117
        },
        {
            "product_id": "tank-top",
            "name": "Tank top, last season",
            "legal_entity": "merch",
            "quantity": 1,
            "base_price": 790,
            "discounts": [],
            "unit_price": 790,
            "total": 790
        }
    ],
    "promo_code": {
        "code": "SUMMER20",
        "applied": false,
        "percent": null,
        "reason": "expired"
    },
    "subtotal": 7270,
    "discount_total": 1171,
    "goods_total": 6099,
    "gift": {
        "name": "Branded water bottle",
        "price": 0
    },
    "delivery": {
        "method": "standard",
        "base_cost": 350,
        "cost": 0,
        "free": true
    },
    "total": 6099,
    "payments": [
        {
            "legal_entity": {
                "id": "merch",
                "name": "Atlas Merch LLC"
            },
            "goods": 3982,
            "delivery": 0,
            "amount": 3982
        },
        {
            "legal_entity": {
                "id": "nutrition",
                "name": "Atlas Nutrition LLC"
            },
            "goods": 2117,
            "delivery": 0,
            "amount": 2117
        }
    ]
}
```

**Example 3: validation errors, returned with status 422.**

```bash
curl -s -X POST http://127.0.0.1:8080/api/cart/calculate \
  -d '{"items":[{"product_id":"nope","quantity":0}],"delivery_method":"drone"}'
```

```json
{
    "error": {
        "code": "validation_failed",
        "message": "The request contains invalid fields.",
        "details": [
            {
                "field": "items[0].product_id",
                "message": "Unknown product \"nope\"."
            },
            {
                "field": "items[0].quantity",
                "message": "Must be an integer from 1 to 999."
            },
            {
                "field": "delivery_method",
                "message": "Must be \"standard\" or \"express\"."
            }
        ]
    }
}
```

The product list, for building requests: `curl -s http://127.0.0.1:8080/api/products`.

## API

### `POST /api/cart/calculate`

| Field | Rules |
|---|---|
| `items` | Required. 1–100 lines of `{"product_id": string, "quantity": int 1–999}`. Repeated products are merged, then the summed quantity is range-checked. |
| `customer_id` | Optional. A known id makes a registered buyer. An unknown id is a validation error. Absent or `null` means a guest. |
| `promo_code` | Optional. Trimmed and case-insensitive. |
| `delivery_method` | Optional. `standard` (the default) or `express`. |

The request never carries prices or a "registered" flag.

**Response fields**
- `discounts[].amount` is per unit.
- `subtotal` = Σ base price × quantity.
- `goods_total` = Σ line totals.
- `discount_total` = `subtotal` − `goods_total`.
- `total` = `goods_total` + delivery cost = Σ `payments[].amount`.
- `promo_code` is `null` when none was sent. When the code is not applied,
  `reason` is `unknown`, `expired` or `min_order_amount_not_reached`.

An invalid promo code is not an error. The cart page has to show totals
either way.

### `GET /api/products`

Returns the product list: id, name, price, category ids and legal entity.

### Errors

Every error uses this shape:
`{"error": {"code", "message", "details": [{"field", "message"}]}}`.

| Status | `code` | When |
|---|---|---|
| 400 | `invalid_json` | The body is not a JSON object. |
| 404 | `not_found` | Unknown path. |
| 405 | `method_not_allowed` | Wrong method. The response carries an `Allow` header. |
| 422 | `validation_failed` | Bad fields, or an unknown product or customer. All errors are reported at once. |
| 500 | `internal_error` | Anything else. No internals are leaked. |

## Code layout

| Path | Contents |
|---|---|
| `src/Domain` | The pure calculation core: no HTTP, no file I/O, no clock. `CartCalculator` applies the rules; `PromotionResolver` picks the category promotion; `Catalog` is the in-memory data; `Result/` holds the immutable result. |
| `src/Application` | `CartFactory` (request array → `Cart`, collecting every field error), `Clock` with `SystemClock` and `FixedClock`. |
| `src/Infrastructure` | `JsonCatalogLoader`, which reads and validates `data/catalog.json`. |
| `src/Http` | `Kernel` (routing, error mapping), `CalculationPresenter` (result → API JSON), `Response`. |
| `public/index.php` | The front controller. It only reads globals, wires everything together and emits JSON. Under `php -S` it also lets the server serve the static cart page. |
| `public/index.html`, `app.js`, `style.css` | The Vue cart page. |

Rule parameters (percentages, threshold, gift, delivery prices, which legal
entity charges delivery) live in `data/catalog.json`, never in code.

## Where the rules live

| Business rule | Code | Config in `catalog.json` |
|---|---|---|
| Category promotion: best active one, inherited down the tree, hidden categories skipped | `PromotionResolver::bestFor()` | `promotions`, `categories[].parent_id` / `hidden` |
| Promotion and promo code dates (Moscow calendar days) | `Promotion::isActiveOn()`, `PromoCode::isExpiredOn()`, `StoreCalendar` | `promotions[].starts_on` / `ends_on`, `promo_codes[].expires_on` |
| Order of discounts | `CartCalculator::calculate()`, `CartCalculator::priceLine()` | — |
| Rounding (half up, whole rubles, each step) | `CartCalculator::applyDiscount()` | — |
| Registered buyer discount | `CartCalculator::priceLine()`, `CartFactory` (customer lookup) | `settings.registered_customer_discount_percent`, `customers` |
| Promo code: unknown, expired, minimum order | `CartCalculator::checkPromoCode()` | `promo_codes[].percent` / `expires_on` / `min_order_amount` |
| Gift and free standard delivery threshold | `CartCalculator::calculate()` | `settings.gift_and_free_delivery_threshold`, `settings.gift_name` |
| Delivery prices | `Settings::deliveryCost()` | `settings.delivery_costs.standard` / `express` |
| Payment split, and who charges delivery | `CartCalculator::payments()` | `products[].legal_entity_id`, `settings.delivery_legal_entity_id` |
| Request limits (1–100 lines, quantity 1–999, merging repeated products) | `CartFactory` | — |

## Decisions on ambiguous rules

1. **Order of discounts.** Discounts apply to the unit price in sequence,
   each on the already reduced price: category promotion → registered buyer
   5% → promo code. "Not cumulative" is read as scoped to its own sentence:
   several category promotions do not add up. The registered discount and
   the promo code ("an additional discount") do stack with the promotion.
2. **Several promotions.** A product gets one category promotion: the
   largest percent among the active ones reachable through any of its
   categories. On a tie, the lowest promotion id wins.
3. **Nested categories.** A promotion on a category applies to every
   descendant, at any depth.
4. **Hidden categories.** Hidden is inherited: a category counts as hidden
   when it or any ancestor is hidden. Such a category contributes no
   promotion of its own and passes none down from above. A product in a
   hidden category can still be bought, and it still gets promotions
   through its other, visible categories.
5. **Promotion dates.** Calendar dates in Moscow time, both ends inclusive.
6. **Promo code expiry.** A code is valid through the end of its expiry
   date, Moscow time.
7. **Promo code minimum order.** Compared with the goods amount after the
   category and registered discounts, before the promo code itself, without
   delivery.
8. **Promo code scope.** The code applies to every line, including lines
   that already have a category promotion. It does not apply to delivery.
9. **Gift and free delivery threshold.** One threshold, compared with
   `goods_total` after all discounts (promo code included), without
   delivery. `>=` qualifies.
10. **Gift.** A fixed item from settings, returned in the separate `gift`
    field. Its price is 0 and it is not part of any payment.
11. **Delivery.** `standard` is free from the threshold. `express` always
    costs its full price.
12. **Rounding.** Whole rubles, half up, after each discount step, on the
    unit price. Line total = unit price × quantity, so lines, totals and
    payments always add up exactly.
13. **Payment split.** One payment per legal entity that has goods in the
    cart. Delivery is charged by the legal entity named in settings. If that
    entity has no goods in the cart, delivery goes to the payment with the
    largest goods amount, so there is never a delivery-only payment.
14. **Registered buyer.** Decided on the server by looking `customer_id` up
    in the data file. In production this would come from the auth session.
15. **Time.** The server clock in `Europe/Moscow`, never taken from the
    request. `APP_NOW` overrides it for reproducible demos.

Smaller API details the plan left open:

- `gift` is `{"name", "price": 0}`.
- `promo_code.percent` is `null` when the code is not applied.
- Error responses always include `details`, as an empty list when there are
  none.
- When repeated lines for one product add up to more than 999, the error
  points at the `quantity` of the product's first line.

## Not done, and how it would be done

- **Frontend build.** A Vite (or Nuxt) app with single-file components and
  a few component tests, instead of the no-build page.
- **Calculator split.** If the rules keep growing: one class per rule (a
  discount-rule interface, promo code, delivery, gift and payment policies)
  with `Money`/`Percent` value objects. At the current size, one short
  calculator is easier to read.
- **Yii2 integration.** The domain core has no framework dependencies. It
  would become a component, with a controller in place of `Kernel`.
- **Persistence.** Database tables and repositories instead of the JSON
  file, with the same `Catalog` interface for the calculator.
- **Stock.** Out-of-stock and purchase-limit checks in `CartFactory`.
- **Promotion exclusions.** Per-promotion rules, such as "not combinable
  with promo codes", as flags on promotions and codes.
- **Kopeck precision.** Money in kopecks (still `int`), rounding only for
  display.
- **Auth.** Customer identity taken from the session or token instead of
  `customer_id`.
- **OpenAPI.** A spec for the API.
- **CI.** Static analysis (PHPStan or Psalm) and the test suite run on
  every push.

## Time spent and AI usage

- **AI usage:** the implementation plan (`docs/PLAN.md`) and the code, tests
  and this README were produced with Claude Code (Anthropic).
- **Time spent:** about 1 hour of my own time.
- **My part:** reviewing the architecture and the code for good practices,
  and directing the changes that came out of that review. I did not write
  the code by hand. For example:
  - asked for the business rules to be visibly separated from the code,
    considered a DDD restructuring and dropped it as too heavy for a task
    of this size (see `docs/PLAN.md`);
  - had `CartFactory::lines()` split into four single-purpose methods after
    finding it did too much;
  - asked for the Vue cart page and the Docker setup.
