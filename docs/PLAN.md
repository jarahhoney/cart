# Implementation plan: cart calculation service

Test assignment: an HTTP API that accepts a cart and returns the calculation
(line prices, total, delivery, amount of each payment), plus a small Vue cart
page. PHP 8.2+, no framework, catalog in a JSON file.

This plan fixes the design and every rule interpretation so the
implementation does not need to re-decide them.

## 0. Status

- **Done (commits 1–7):** skeleton, domain model, promotion resolver, cart
  calculator with discounts, promo codes, gift, delivery, payment split, JSON
  catalog loader, demo data, unit tests. All of it in a flat `src/Domain`
  with one procedural `CartCalculator` and raw `int` money.
- **Changed since then:** the code is restructured as tactical DDD with one
  class per business rule (sections 1–4), and a Vue cart page is added
  (section 9). The rule interpretations, API contract and demo data are
  unchanged.
- **Next:** section 11, from step 8.

## 1. Approach

- Plain PHP 8.2+ (`declare(strict_types=1)` everywhere), Composer PSR-4
  autoload (`App\` → `src/`), PHPUnit 11. No framework.
- **Tactical DDD, kept proportionate.** Four layers, dependencies point
  inward only:

  ```
  Http  →  Application  →  Domain  ←  Infrastructure
  ```

  The Domain knows nothing about HTTP, JSON, files or the system clock.
- **Rule parameters live in config, rule logic lives in the domain.**
  Percentages, thresholds, dates, delivery prices, the gift and the legal
  entity that charges delivery are data in `data/catalog.json`. No such
  number appears in code. Each business rule is one small named class
  (section 4). There is no rules engine and no DSL in config.
- **Ubiquitous language.** Names follow the task's vocabulary: cart, line,
  promotion, promo code, registered buyer, gift, delivery, payment, legal
  entity.
- The request never carries prices or a "registered" flag, only identifiers.
- Deliberately left out: domain events, CQRS and buses, the specification
  pattern, typed id classes, a DI container, abstract base classes, and any
  interface with a single implementation other than repositories and
  `Clock`.

## 2. Layout

```
public/
    index.php                       front controller (php -S friendly)
    index.html  app.js  style.css   Vue cart page
    vendor/vue.esm-browser.prod.js  vendored Vue 3, no build step
data/catalog.json                   catalog, promotions, promo codes, settings

src/Domain/
    Shared/
        Money.php                   whole rubles; owns the rounding rule
        Percent.php                 0–100, validated
        Quantity.php                1–999, validated
        DatePeriod.php              inclusive calendar dates, Moscow time
        StoreCalendar.php           the store's time zone
    Catalog/
        Product.php                 id, name, price, categories, legal entity
        Category.php                id, name, parent, hidden
        CategoryTree.php            ancestry and "effectively hidden"
        LegalEntity.php
        ProductRepository.php       interface
    Customer/
        Customer.php
        CustomerRepository.php      interface
    Cart/
        Cart.php                    aggregate root, enforces cart invariants
        CartLine.php                product + quantity
        DeliveryMethod.php          enum: standard | express
    Pricing/
        Promotion.php               category, percent, period
        PromotionRepository.php     interface
        PromotionResolver.php       best active promotion for a product
        PromoCode.php               code, percent, expiry, minimum order
        PromoCodeRepository.php     interface
        PromoCodePolicy.php         accepted, or refused with a reason
        PromoCodeDecision.php       result of the policy
        DiscountRule.php            interface: discount for a line, or none
        CategoryPromotionDiscount.php
        RegisteredBuyerDiscount.php
        PromoCodeDiscount.php
        Discount.php                type, label, percent
        PricingContext.php          time, buyer, accepted promo code
        LinePricer.php              applies the discount rules in order
        PricedLine.php              base price, applied discounts, totals
        CartCalculator.php          orchestrates the whole calculation
        Calculation.php             the result
    Checkout/
        DeliveryPolicy.php          delivery cost, free threshold
        DeliveryQuote.php
        GiftPolicy.php              gift from a threshold
        Gift.php
        PaymentSplitter.php         one payment per legal entity
        Payment.php

src/Application/
    CalculateCartCommand.php        input as plain values
    CalculateCartHandler.php        the use case
    ValidationException.php         field errors
    Clock.php  SystemClock.php  FixedClock.php

src/Infrastructure/
    InMemoryCatalog.php             implements all repository interfaces
    JsonCatalogLoader.php           catalog.json → InMemoryCatalog + settings
    StoreSettings.php               the `settings` section, as value objects

src/Http/
    Kernel.php                      handle(method, path, rawBody): Response
    Response.php
    CalculateCartRequest.php        JSON body → command, type checks
    CalculationPresenter.php        Calculation → array of plain values
    Bootstrap.php                   composition root: wires everything

tests/Unit/  tests/Functional/
```

## 3. Building blocks

**Value objects** are immutable, validate themselves in the constructor and
are compared by value. Inside the domain there are no raw `int` amounts or
percents.

- `Money`: whole rubles. `plus`, `minus`, `times(Quantity)`,
  `reduceBy(Percent)`, comparisons. `reduceBy` is the only place that
  rounds.
- `Percent`, `Quantity`: range-checked numbers.
- `DatePeriod`: start and end calendar dates, both inclusive, with
  `contains(DateTimeImmutable)` evaluated in Moscow time.

**Entities:** `Product`, `Category`, `LegalEntity`, `Customer`, `Promotion`,
`PromoCode`. `CategoryTree` is a domain object that answers "which visible
categories does a promotion on X reach" and "is this category effectively
hidden".

**Aggregate:** `Cart` is the root, `CartLine` is inside it. The cart
enforces its own invariants: at least one line, at most 100 lines, the same
product is merged into one line, quantities stay in range. It also holds the
buyer (`Customer` or guest), the promo code as entered, and the delivery
method. It holds resolved `Product` objects, never prices from the client.

**Repositories:** interfaces in the Domain, one per thing that is looked up
(`ProductRepository`, `PromotionRepository`, `PromoCodeRepository`,
`CustomerRepository`). `InMemoryCatalog` in Infrastructure implements all of
them; `JsonCatalogLoader` fills it from the file, and tests fill it by hand.

**Domain services and policies:** the rule classes in section 4, with
`CartCalculator` as the orchestrator. Each policy receives its parameters as
value objects through the constructor.

**Application service:** `CalculateCartHandler` is the single use case. It
looks up products and the customer, builds the `Cart`, reads the time from
`Clock`, calls `CartCalculator` and returns the `Calculation`. It collects
every input problem into one `ValidationException` with field paths.

**Composition root:** `Http\Bootstrap` loads `catalog.json` and constructs
the policies from the `settings` section. It is the only place that knows
all layers.

## 4. Where the rules live

| Business rule | Class | Parameters (`catalog.json`) |
|---|---|---|
| Whole rubles, rounding half up | `Shared\Money::reduceBy` | — |
| Dates are Moscow calendar dates, inclusive | `Shared\DatePeriod`, `StoreCalendar` | — |
| Promotion applies to nested categories; hidden categories | `Catalog\CategoryTree` | `categories[].parent_id`, `categories[].hidden` |
| One promotion per product, the best active one | `Pricing\PromotionResolver` | `promotions[]` |
| Category promotion discount | `Pricing\CategoryPromotionDiscount` | `promotions[]` |
| Registered buyer discount | `Pricing\RegisteredBuyerDiscount` | `settings.registered_customer_discount_percent`, `customers[]` |
| Promo code discount | `Pricing\PromoCodeDiscount` | `promo_codes[].percent` |
| Promo code validity: unknown, expired, minimum order | `Pricing\PromoCodePolicy` | `promo_codes[].expires_on`, `promo_codes[].min_order_amount` |
| Order in which discounts apply | list passed to `Pricing\LinePricer` in `Http\Bootstrap` | — |
| Gift from a threshold | `Checkout\GiftPolicy` | `settings.gift_and_free_delivery_threshold`, `settings.gift_name` |
| Delivery cost, free standard delivery, express never free | `Checkout\DeliveryPolicy` | `settings.delivery_costs`, `settings.gift_and_free_delivery_threshold` |
| Split into payments, who charges delivery | `Checkout\PaymentSplitter` | `products[].legal_entity_id`, `settings.delivery_legal_entity_id` |
| Cart limits: not empty, 100 lines, merge duplicates | `Cart\Cart` | — |

### Calculation flow

`CartCalculator::calculate(Cart, now)` reads as the list of rules:

1. Price every line **without** a promo code: `LinePricer` runs the discount
   rules in order (category promotion, registered buyer, promo code) and
   each rule returns a `Discount` or nothing. With no accepted code in the
   `PricingContext`, the promo code rule returns nothing.
2. Sum the lines: this is the amount the promo code minimum is compared
   with.
3. `PromoCodePolicy` decides: accepted, or refused with a reason.
4. If accepted, price every line again with the code in the context.
5. Sum the lines: the goods total.
6. `GiftPolicy` → gift or none.
7. `DeliveryPolicy` → delivery quote.
8. `PaymentSplitter` → payments.

Adding a discount type is one new `DiscountRule` class plus one entry in the
ordered list. Changing a number is a `catalog.json` edit.

## 5. API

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
`expired`, `min_order_amount_not_reached` when `applied` is false. `gift` is
`null` or `{"name": "..."}`.

### `GET /api/products`

Lists products (id, name, price, category ids, legal entity) so a reviewer
and the cart page can build a request.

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

Where validation happens: `Http\CalculateCartRequest` checks shape and types;
`CalculateCartHandler` checks that products and the customer exist and
builds the value objects; `Cart` checks its own invariants. All three report
through the same `ValidationException`.

## 6. Rule interpretations (go into the README)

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

## 7. Demo data (`data/catalog.json`, already written)

Sections: `legal_entities`, `categories`, `products`, `promotions`,
`promo_codes`, `customers`, `settings`.

- Legal entities: `nutrition`, `merch` (invented names).
- Categories: `sports-nutrition` → `protein`, `creatine`, `bars`;
  `merch` → `apparel`, `accessories`; `clearance` (hidden, root) →
  `clearance-apparel` (visible child of a hidden parent).
- Nine products covering: two categories with different promotions; a
  promotion that comes only from an ancestor; a hidden category plus a
  visible one; a hidden category only; both legal entities.
- Promotions: `sports-nutrition` 7% (2026-12-01..2027-01-31), `protein` 15%
  (2026-12-01..2026-12-31), `apparel` 20% (2026-12-05..2027-01-10), `merch`
  10% (2026-11-20..2026-11-30, expired), `clearance` 50% (active but hidden).
- Promo codes: `WELCOME10` 10% until 2027-06-30; `BIG15` 15% until
  2026-12-31, minimum 5000; `SUMMER20` 20%, expired 2026-08-31.
- Customers: `c-1001`, `c-1002`.
- Settings: `registered_customer_discount_percent` 5;
  `gift_and_free_delivery_threshold` 5000; `gift_name`; `delivery_costs`
  standard 350, express 700; `delivery_legal_entity_id` `nutrition`.

The loader validates the file on load (unknown parent or category, legal
entity references, percent range, non-negative prices, category cycles) and
fails with a clear message.

## 8. Time

`Clock` is an Application interface. `SystemClock` returns the current
instant, or `APP_NOW` when set. `FixedClock` is for tests. The domain
receives `now` as an argument and converts to Moscow dates in `DatePeriod`.

## 9. Vue cart page

Small, with no build step and no Node needed to run it.

- Vue 3 Composition API in a `<script type="module">`, loaded from a
  vendored `public/vendor/vue.esm-browser.prod.js`, served by the same
  `php -S` server. Files: `public/index.html`, `public/app.js`,
  `public/style.css`. The page is at `/`, the API under `/api/`.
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

## 10. Tests

Unit tests fill an `InMemoryCatalog` by hand and use `FixedClock`; they do
not depend on `data/catalog.json`.

- Value objects: `Money` arithmetic and rounding (including the worked
  check), `Percent` and `Quantity` ranges, `DatePeriod` boundaries including
  the Moscow day boundary for a UTC instant.
- `CategoryTree`: ancestry, hidden, visible child of a hidden parent, cycle
  guard.
- `PromotionResolver`: own category; parent and grandparent; best of
  several; tie; before, on and after the period; hidden plus visible
  category.
- Each rule class on its own: the three `DiscountRule`s, `PromoCodePolicy`
  (unknown, expired, last valid day, minimum reached exactly, missed by one
  ruble), `GiftPolicy`, `DeliveryPolicy` (threshold exactly, missed by one,
  express never free), `PaymentSplitter` (two entities, one entity, delivery
  fallback).
- `Cart`: invariants and merging.
- `CartCalculator`: stacking order end to end; minimum measured before the
  code; a promo code that pushes the total below the threshold; invariants
  (Σ lines = goods total, Σ payments = total) over a data provider.
- `CalculateCartHandler`: unknown product, unknown customer, all errors
  collected with field paths.
- `JsonCatalogLoader`: loads the shipped file; rejects a broken reference.
- Functional `Kernel`: happy path, 400, 404, 405, 422, products list.

The existing calculator tests are kept and adapted, so the refactor is
checked against behaviour that already passes.

## 11. Commit sequence

On `main`, one commit per step with its tests, pushed every step or two.

1. ✅ Project skeleton and plan.
2. ✅ Domain model and in-memory catalog.
3. ✅ Promotion resolver.
4. ✅ Cart calculator: line pricing and discounts.
5. ✅ Promo codes.
6. ✅ Gift, delivery and payment split.
7. ✅ JSON catalog loader and demo data.
8. Value objects (`Money`, `Percent`, `Quantity`, `DatePeriod`); domain
   moved into subdomain namespaces.
9. One class per rule: discount rules and `LinePricer`, `PromoCodePolicy`,
   `GiftPolicy`, `DeliveryPolicy`, `PaymentSplitter`; `CartCalculator`
   becomes the orchestrator.
10. `Cart` aggregate invariants, `CategoryTree`, repository interfaces,
    `InMemoryCatalog`.
11. Application use case: command, handler, validation, clock.
12. HTTP kernel, request, presenter, composition root, front controller,
    functional tests.
13. Vue cart page.
14. README.

## 12. README

Short, in English:

- Requirements; how to run (`composer install`,
  `php -S 127.0.0.1:8080 -t public public/index.php`, `APP_NOW`), how to
  open the cart page, how to run the tests, two or three `curl` examples
  with real output.
- API reference (section 5, condensed).
- Architecture: the layers, the dependency rule, one line per building
  block type; and the "Where the rules live" table (section 4).
- Decisions on ambiguous rules (section 6).
- Not done, and how it would be done: Vite/Nuxt app with single-file
  components instead of the no-build page; Yii2 integration; a database
  instead of a JSON file; out-of-stock and purchase limits; per-promotion
  exclusions; kopeck precision; auth; OpenAPI spec; static analysis in CI.
- Time spent and AI usage. **Do not invent these.** State what is true: the
  plan and the code were produced with Claude Code. Leave clearly marked
  placeholders for the candidate's own time and for what they changed
  themselves.

## 13. Definition of done

- `vendor/bin/phpunit` passes.
- Server starts; the README `curl` examples return what the README shows;
  the cart page loads and recalculates without console errors.
- No money or percent literals for business rules in `src/`.
- Nothing in `src/Domain` imports from `Application`, `Infrastructure` or
  `Http`.
- `git status` clean, everything pushed to `origin/main`.

## 14. Environment notes

- `composer install` can be slow here: dist downloads may fall back to git
  clones. See `/root/.ccr/README.md` if the proxy refuses a host.
- Out of scope unless asked: Docker, CI.
