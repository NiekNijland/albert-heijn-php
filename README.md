# Albert Heijn PHP

[![Tests](https://img.shields.io/github/actions/workflow/status/nieknijland/albert-heijn-php/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/nieknijland/albert-heijn-php/actions/workflows/run-tests.yml)

Unofficial PHP client for Albert Heijn's mobile API (`https://api.ah.nl`) and public website. Framework-agnostic: Guzzle for HTTP behind an injectable transport, pluggable token stores, injectable clock.

This project is unofficial and is not affiliated with, endorsed by or sponsored by Albert Heijn or Ahold Delhaize. It talks to undocumented endpoints that can change or disappear without notice. Use it for personal projects and respect AH's terms and rate limits.

Requires PHP 8.4+ with `ext-dom`, `ext-json` and `ext-mbstring`.

## Installation

The package is installed from GitHub (it is not published on Packagist):

```bash
composer config repositories.albert-heijn-php vcs https://github.com/nieknijland/albert-heijn-php
composer require nieknijland/albert-heijn-php:^0.1
```

## Quick start

```php
use NiekNijland\AlbertHeijn\AlbertHeijn;
use NiekNijland\AlbertHeijn\Data\SearchOptions;

$ah = new AlbertHeijn;

$page = $ah->products()->search(new SearchOptions(query: 'melk', size: 5));

foreach ($page->products as $product) {
    printf("%s: %.2f EUR\n", $product->title, ($product->priceCents ?? 0) / 100);
}

$avocado = $ah->products()->get(129400);   // includes trade item data (ingredients, allergens, nutrition)
$periods = $ah->bonus()->periods();
```

Public reads work anonymously. Account operations need a connected profile, see [Login flow](docs/login-flow.md):

```php
$account = $ah->forProfile('personal');

$basket = $account->basket()->get();
$account->basket()->addChecked(129400, 1);       // refuses to touch a basket that is linked to an order
$account->favorites()->create('Weekmenu');
$receipts = $account->account()->receipts(offset: 0, limit: 20);
```

## What it can do

Read access to the catalogue, recipes, categories, Bonus, stores and delivery availability, plus basket and favourite-list writes. There is no checkout, payment, order placement, delivery booking, arbitrary GraphQL or arbitrary URL fetch, and unsupported operations are not guessed. Everything marked "anonymous" works without an account; basket, favourites and account need a connected profile.

| Accessor | Methods | Account |
|---|---|---|
| `products()` | `search(SearchOptions)`, `get($id)` (typed `Product` with trade item data, GraphQL), `many($ids)` (max 20 distinct, one request, unknown ids skipped), `iterate($options, $maxPages = 5, $bonusOnly = false)` (lazy generator, max 100 pages), `tradeItem($id)`, `crossSells($id, $limit = 10)`, `alternatives($id, $size = 10)`, `otherSorts($id)`, `convertId($hqId)` | anonymous |
| `recipes()` | `search(RecipeSearchOptions)`, `get($idOrUrl)`, `suggest($query)`, `related($id)`, `forProduct($productId)`, `ingredientProducts($id, $servings = null)` (recipe ingredients as purchasable products) | anonymous |
| `categories()` | `topLevel()`, `tree($id)` (whole subtree), `byName($slug)`, `path($productIds)`, `products($id, SearchOptions)` | anonymous |
| `bonus()` | `periods()`, `section($category, $date)`, `promotions(BonusPromotionOptions)` (whole week, spotlight or one group with products), `categories()` | anonymous |
| `stores()` | `search(StoreQuery)` (postal code or coordinates), `get($id)`, `suggestLocations($text)` | anonymous |
| `delivery()` | `address($postalCode, $houseNumber, $suffix = null)`, `slots(DeliveryAddress)`: read-only, never books a slot | anonymous |
| `search()` | `suggest($query)`, `products(SearchProductsOptions)` (facets: brand, bonus, nutri-score, diet) | anonymous |
| `basket()` | `get()`, `add()`, `setQuantity()`, `remove()`, `addMany()`, `addChecked()`, `setQuantityChecked()`, static `assertNoOrderContext()` | connected |
| `favorites()` | `all()`, `get($id)`, `create($name)`, `addProduct()`, `removeItems()` | connected |
| `account()` | `profile()`, `receipts()`, `receipt($id)`, `activeOrder()` | connected |
| `website()` | `page($pathOrUrl)` (best effort: AH blocks most page requests) | none |
| `auth()` | `loginUrl()`, `login()`, `importRefreshToken()`, `logout()` | |

`Product`, `ProductPage` and `TokenSet` are typed, as are the options objects (`SearchOptions`, `RecipeSearchOptions`, `BonusPromotionOptions`, `StoreQuery`, `SearchProductsOptions`, `DeliveryAddress`; all validated in their constructors, before any request) and the website `PageResult`. Everything else (recipes, categories, promotions, stores, slots, baskets, receipts, trade items) is a plain array with AH's original field names and units (prices in euros, as AH sends them).

## Safety notes

- Writes are never replayed. A failed or unconfirmed write throws `AhException` with `outcomeUnknown = true`; read the basket or list before trying again.
- `Basket::addChecked()` and `setQuantityChecked()` read the basket first and refuse with reason `order_protected` when it is linked to an order. This is a precheck, not an atomic guarantee: AH can attach an order between the read and the write.
- Tokens, codes and response bodies never appear in exception messages, `print_r()`/`var_dump()` of a `TokenSet`, or JSON output. Tokens are stored in plain text by the file store: protect the directory or wrap the store in an encrypting decorator ([example](docs/installation-and-setup.md#encrypting-tokens)).
- Rotating refresh tokens must have exactly one owner process. See [Resilience](docs/resilience.md).
- The website scraper (`website()`) runs `curl-impersonate` and is best effort: AH currently answers 403 ("access denied") to most page requests, and the SDK does not try to get around that. Recipes, categories and everything else use the mobile API.
- Delivery is read-only: `delivery()->slots()` shows availability for an address and never reserves a slot. The address is personal data; the SDK never logs it.
- Run `composer test-live` only deliberately: live tests read public data and never send mutations.

## Errors

Every failure is an `AhException` with a `reason` (`Reason` enum), a safe `message`, optional `status`, optional `retryAfter` in seconds and `outcomeUnknown`:

```php
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Exception\Reason;

try {
    $ah->forProfile('personal')->basket()->addChecked(129400);
} catch (AhException $e) {
    match ($e->reason) {
        Reason::OrderProtected => print "Basket belongs to an order\n",
        Reason::RateLimited => print "Retry in {$e->retryAfter} seconds\n",
        default => print $e->reason->value.': '.$e->getMessage().($e->outcomeUnknown ? ' (outcome unknown)' : '')."\n",
    };
}
```

## Testing your code

`Testing\FakeAlbertHeijn` wires a real client to a scripted transport, website fetcher, in-memory token store and a clock that records sleeps:

```php
use NiekNijland\AlbertHeijn\Testing\FakeAlbertHeijn;
use NiekNijland\AlbertHeijn\Testing\ProductFactory;

$fake = (new FakeAlbertHeijn)->connect('personal');
$fake->seedSearch([ProductFactory::card(129400, 'AH Avocado', 1.99)]);

$page = $fake->client('personal')->products()->search();
```

See [Testing](docs/testing.md).

## Documentation

[Introduction](docs/introduction.md), [Installation and setup](docs/installation-and-setup.md), [Usage](docs/usage.md), [Login flow](docs/login-flow.md), [Resilience](docs/resilience.md), [Testing](docs/testing.md), [Changelog](docs/changelog.md).

## Development

```bash
composer test              # Unit tests
composer test-live         # Opt-in live tests (public data only)
composer analyse           # PHPStan level 8 + strict rules
composer format            # Laravel Pint
composer rector            # Rector
composer codestyle         # Rector + Pint + PHPStan
```

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Security

Please see [SECURITY](SECURITY.md) for how to report vulnerabilities.

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
