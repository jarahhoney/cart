# Implementation plan: cart calculation service

Test assignment: an HTTP API that accepts a cart and returns the calculation
(line prices, total, delivery, amount of each payment), plus a small Vue cart
page. PHP 8.2+, no framework, catalog in a JSON file. This plan fixes the
design and every rule interpretation so the implementation does not need to
re-decide them.

A layered DDD restructuring (value objects, aggregate, repositories, one
class per rule) was considered and dropped as too much for a task of this
size. The design stays flat: a pure calculation core with the rule
parameters in `data/catalog.json`.

## 1. Approach

- Plain PHP 8.2+ (`declare(strict_types=1)` everywhere), Composer PSR-4
  autoload (`App\` → `src/`), PHPUnit 11. No framework: the task is about the
  rules, and a framework-free core drops into Yii2 as a component.
- The calculation is a **pure domain core**: no HTTP, no file I/O, no system
  clock. The catalog and the current time are passed in.
- A thin HTTP layer parses and validates the request, calls the core and
  serialises the result.
- The request never carries prices or a "registered" flag, only identifiers.
- Money is `int` whole rubles. No floats anywhere.
- Keep it small. No DI container, no interfaces with a single implementation
  except `Clock`, no value-object zoo.

## 2. Layout

```
public/index.php                  front controller (php -S friendly)
public/index.html  app.js  style.css   Vue cart page
public/vendor/vue.esm-browser.prod.js  vendored Vue 3, no build step
data/catalog.json                 catalog, promotions, promo codes, settings
src/Domain/
    Product.php  Category.php  Promotion.php  PromoCode.php  LegalEntity.php
    Settings.php                  percentages, thresholds, delivery prices
    Catalog.php                   immutable in-memory catalog with lookups
    Cart.php  CartLine.php        validated input: resolved products + qty
    DeliveryMethod.php            enum: standard | express
    PromotionResolver.php         best active category promotion for a product
    CartCalculator.php            the calculation
    Result/                       Calculation, LineResult, AppliedDiscount,
                                  PromoCodeResult, DeliveryResult, Payment
src/Application/
    CartFactory.php               array payload -> Cart, collects field errors
    ValidationException.php
    Clock.php  SystemClock.php  FixedClock.php
src/Infrastructure/
    JsonCatalogLoader.php         data/catalog.json -> Catalog (validates file)
src/Http/
    Kernel.php                    handle(method, path, rawBody): Response
    Response.php                  status + array payload
    CalculationPresenter.php      Calculation -> array
tests/Unit/                       calculator, resolver, factory, loader
tests/Functional/                 Kernel end to end, no web server needed
```

`Kernel::handle()` takes plain values and returns a `Response`, so functional
tests call it directly. `public/index.php` only reads globals, calls the
kernel and emits JSON.

## 3. API

### `POST /api/cart/calculate`

```json
{
  "items": [
    {"product_id": "whey-1kg", "quantity": 2},
    {"product_id": "tshirt", "quantity": 1}
  ],
  "customer_id": "c-1001",
  "promo_code": "WELCOME10",
  "delivery_method": "standard"
}
```

- `items`: required, 1–100 lines. `product_id` string, `quantity` integer
  1–999. Repeated products are merged (quantities summed, then range-checked).
- `customer_id`: optional. Present and known → registered buyer. Present and
  unknown → validation error. Absent or null → guest.
- `promo_code`: optional, trimmed, case-insensitive.
- `delivery_method`: optional, `standard` (default) or `express`.

Response `200`:

```json
{
  "calculated_at": "2026-12-07T15:04:05+03:00",
  "currency": "RUB",
  "lines": [
    {
      "product_id": "whey-1kg",
      "name": "Whey protein 1 kg",
      "legal_entity": "nutrition",
      "quantity": 2,
      "base_price": 2490,
      "discounts": [
        {"type": "category_promotion", "name": "New Year protein sale", "percent": 15, "amount": 373},
        {"type": "registered_customer", "name": "Registered buyer", "percent": 5, "amount": 106},
        {"type": "promo_code", "name": "WELCOME10", "percent": 10, "amount": 201}
      ],
      "unit_price": 1810,
      "total": 3620
    }
  ],
  "promo_code": {"code": "WELCOME10", "applied": true, "percent": 10, "reason": null},
  "subtotal": 4980,
  "discount_total": 1360,
  "goods_total": 3620,
  "gift": null,
  "delivery": {"method": "standard", "base_cost": 350, "cost": 350, "free": false},
  "total": 3970,
  "payments": [
    {"legal_entity": {"id": "nutrition", "name": "..."}, "goods": 3620, "delivery": 350, "amount": 3970}
  ]
}
```

`subtotal` = Σ base price × quantity; `goods_total` = Σ line totals;
`discount_total` = `subtotal` − `goods_total`; `total` = `goods_total` +
delivery cost = Σ payment amounts. Discount `amount` is per unit.
`promo_code` is `null` when none was sent; `reason` is one of `unknown`,
`expired`, `min_order_amount_not_reached` when `applied` is false.

### `GET /api/products`

Lists products (id, name, price, category ids, legal entity) so a reviewer or
a cart page can build a request.

### Errors

One shape for all errors:

```json
{"error": {"code": "validation_failed", "message": "...", "details": [{"field": "items[1].quantity", "message": "..."}]}}
```

| Status | code | When |
|---|---|---|
| 400 | `invalid_json` | body is not a JSON object |
| 404 | `not_found` | unknown path |
| 405 | `method_not_allowed` | wrong method, with `Allow` header |
| 422 | `validation_failed` | bad fields, unknown product or customer; all errors reported at once |
| 500 | `internal_error` | anything else; no internals leaked |

An invalid promo code is **not** an error: the cart is still calculated and
`promo_code.applied` is false with a reason. A cart page has to show totals
either way.

## 4. Rule interpretations (go into the README)

1. **Order of discounts.** Applied to the unit price in sequence, each on the
   already reduced price: category promotion → registered buyer 5% → promo
   code. "Not cumulative" is read as scoped to its own sentence: several
   category promotions do not add up. The registered discount and the promo
   code ("an additional discount") do stack with it.
2. **Several promotions.** A product gets one category promotion: the largest
   percent among all active ones reachable through any of its categories.
   Ties: lowest promotion id.
3. **Nested categories.** A promotion on a category applies to every
   descendant at any depth.
4. **Hidden categories.** Hidden is inherited: a category is effectively
   hidden when it or any ancestor is hidden. An effectively hidden category
   contributes no promotion of its own and passes none down from above. A
   product in a hidden category can still be bought, and still gets
   promotions through its other, visible categories.
5. **Promotion dates.** Calendar dates in Moscow time, both ends inclusive
   (start 00:00:00, end 23:59:59).
6. **Promo code expiry.** Valid through the end of the expiry date, Moscow
   time.
7. **Promo code minimum order.** Compared with the goods amount after the
   category and registered discounts, before the promo code itself, without
   delivery.
8. **Promo code scope.** Applies to every line, including lines that already
   have a category promotion. Does not apply to delivery.
9. **Gift and free delivery threshold.** One threshold, compared with
   `goods_total` (after all discounts, promo code included, without
   delivery). `>=` qualifies.
10. **Gift.** A fixed item from settings, returned in a separate `gift`
    field, price 0, not part of any payment.
11. **Delivery.** `standard` is free from the threshold; `express` always
    costs its full price.
12. **Rounding.** Whole rubles, half up, after each discount step, on the
    unit price: `intdiv(price * (100 - percent) + 50, 100)`. Line total =
    unit price × quantity, so lines, total and payments always add up.
13. **Payment split.** One payment per legal entity that has goods in the
    cart (one entity → one payment). Delivery is charged by the legal entity
    named in settings; if that entity has no goods in the cart, delivery goes
    to the payment with the largest goods amount, so nobody gets a
    delivery-only payment.
14. **Registered buyer.** Decided on the server by looking `customer_id` up
    in the data file. In production this comes from the auth session.
15. **Time.** Server clock in `Europe/Moscow`, never taken from the request.
    `APP_NOW` (for example `2026-12-10 12:00`, read as Moscow time) overrides
    it so the demo data stays reproducible after the invented dates pass.

Worked check for rounding: 2490 → −15% → 2117 → −5% → 2011 → −10% → 1810.

## 5. Demo data (`data/catalog.json`)

Sections: `legal_entities`, `categories`, `products`, `promotions`,
`promo_codes`, `customers`, `settings`.

- Legal entities: `nutrition` (sports nutrition), `merch` (merchandise).
  Invented names.
- Categories: `sports-nutrition` → `protein`, `creatine`, `bars`;
  `merch` → `apparel`, `accessories`; `clearance` (hidden, root) →
  `clearance-apparel` (visible child of a hidden parent).
- About nine products, covering: a product in two categories with different
  promotions, a product whose only promotion comes from an ancestor, a
  product in a hidden category plus a visible one, a product only in a
  hidden category, both legal entities.
- Promotions: `sports-nutrition` 7% (2026-12-01..2027-01-31), `protein` 15%
  (2026-12-01..2026-12-31), `apparel` 20% (2026-12-05..2027-01-10), `merch`
  10% (2026-11-20..2026-11-30, expired), `clearance` 50% (active but hidden).
- Promo codes: `WELCOME10` 10% until 2027-06-30; `BIG15` 15% until
  2026-12-31, minimum 5000; `SUMMER20` 20%, expired 2026-08-31.
- Customers: two or three ids.
- Settings: registered discount 5%; threshold 5000; gift name; delivery
  standard 350, express 700; delivery legal entity `nutrition`.

The loader validates the file on load (unknown parent or category, legal
entity references, percent 1–99, non-negative prices, category cycles) and
fails with a clear message.

## 6. Tests

Unit tests build a small `Catalog` in memory and use `FixedClock`; they do
not depend on `data/catalog.json`.

- `PromotionResolver`: own category; inherited from parent and grandparent;
  best of several; tie; before start, on start day, on end day 23:59:59
  Moscow, after end; Moscow day boundary given a UTC instant; hidden
  category; visible child of hidden parent; hidden plus visible category.
- `CartCalculator`: guest without discounts; registered 5%; stacking order
  and the worked rounding check; promo code applied, unknown, expired, valid
  on its last day, minimum reached exactly, minimum missed by one ruble,
  minimum measured before the code; threshold reached exactly and missed by
  one; a promo code that pushes the total below the threshold; express never
  free; two legal entities; single entity; delivery fallback when the
  delivery entity has no goods; invariants (Σ lines = goods total, Σ payments
  = total) over a data provider.
- `CartFactory`: every validation rule, duplicate merging, all errors
  collected.
- `JsonCatalogLoader`: loads the shipped file; rejects a broken reference.
- Functional `Kernel`: happy path, 400, 404, 405, 422, products list.

## 7. Vue cart page

Small, with no build step and no Node needed to run it.

- Vue 3 Composition API in a `<script type="module">`, loaded from a
  vendored `public/vendor/vue.esm-browser.prod.js`, served by the same
  `php -S` server. The page is at `/`, the API under `/api/`. The front
  controller lets the built-in server serve existing static files.
- Product list from `GET /api/products` with an "add" button.
- Cart lines with quantity +/− and remove; buyer select (guest or a demo
  customer id); promo code input; delivery method choice.
- Every change POSTs to `/api/cart/calculate` (short debounce, out-of-order
  responses ignored). An empty cart shows an empty state and calls nothing.
- Shows: per-line base price, applied discounts and line total; promo code
  status with a readable reason; gift; delivery (free or cost); total;
  payments per legal entity; validation and network errors.
- The page computes nothing: every number comes from the API.
- Checked once by hand with headless Chromium. No frontend test suite.

## 8. Commit sequence

Commit after each step, with the tests for that step, on `main`. Messages
describe what and why.

1. ✅ Project skeleton and this plan.
2. ✅ Domain model and catalog lookups.
3. ✅ Promotion resolver with tests.
4. ✅ Cart calculator: line pricing and discounts, with tests.
5. ✅ Promo codes, with tests.
6. ✅ Gift, delivery and payment split, with tests.
7. ✅ JSON catalog loader and demo data, with tests.
8. Request validation (`CartFactory`), with tests.
9. HTTP kernel, front controller, functional tests.
10. Vue cart page.
11. README.

Push after every step or two.

## 9. README

Short, in English:

- Requirements; how to run (`composer install`,
  `php -S 127.0.0.1:8080 -t public public/index.php`, `APP_NOW`), how to
  open the cart page, how to run the tests, two or three `curl` examples
  with real output.
- API reference (section 3, condensed).
- "Where the rules live": a short table of business rule → class and method
  → config key in `catalog.json`. Documentation only; the code stays as it
  is.
- Decisions on ambiguous rules (section 4).
- Not done, and how it would be done: Vite/Nuxt app with single-file
  components instead of the no-build page; splitting the calculator into
  one class per rule with `Money`/`Percent` value objects if the rules keep
  growing; Yii2 integration; persistence instead of a JSON file;
  out-of-stock and purchase limits; per-promotion exclusions; kopeck
  precision; auth; OpenAPI spec; static analysis in CI.
- Time spent and AI usage. **Do not invent these.** State what is true: the
  plan and the code were produced with Claude Code. Leave clearly marked
  placeholders for the candidate's own time and for what they changed
  themselves.

## 10. Definition of done

- `vendor/bin/phpunit` passes.
- Server starts; the README `curl` examples return what the README shows;
  the cart page loads and recalculates without console errors.
- `git status` clean, everything pushed to `origin/main`.

## 11. Environment notes

- `composer install` can be slow here: dist downloads may fall back to git
  clones. Run it once with a long timeout and do not restart it while it is
  progressing. See `/root/.ccr/README.md` if the proxy refuses a host.
- Docker: `Dockerfile` and `compose.yaml` run the service and the tests
  without a local PHP install (added on request).
- Out of scope unless asked: CI.
