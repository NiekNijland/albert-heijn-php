---
title: Testing
weight: 6
---

## In your application

`Testing\FakeAlbertHeijn` builds a real `AlbertHeijn` wired to scripted collaborators, so your code runs through the real validation, token handling and resilience layers without network, processes or sleeping:

```php
use NiekNijland\AlbertHeijn\Http\ConnectionException;
use NiekNijland\AlbertHeijn\Http\Response;
use NiekNijland\AlbertHeijn\Testing\FakeAlbertHeijn;
use NiekNijland\AlbertHeijn\Testing\ProductFactory;

$fake = (new FakeAlbertHeijn)->connect('personal');           // usable member token, no token calls needed

$fake->seedSearch([ProductFactory::card(129400, 'AH Avocado', 1.99, isBonus: true)], totalPages: 3);
$fake->seedProduct(ProductFactory::graphql(129400, 'AH Avocado', 1.99));
$fake->seedProduct(null);                                      // the next get() is not_found
$fake->graphql(['basket' => ['summary' => ['orderId' => null, 'state' => null], 'itemsInOrder' => []]]);
$fake->respond('/mobile-services/bonuspage/v3/metadata', ['periods' => []]);
$fake->transport->on('/graphql', new ConnectionException, Response::json(['data' => ['member' => ['id' => 1]]]));
$fake->seedPage('<html><title>AH</title></html>');           // website fetcher

$client = $fake->client('personal');
// ... exercise your code with $client ...

$fake->transport->requests();   // recorded Request objects (method, url, headers, body)
$fake->clock->sleeps();         // exact sleep durations in milliseconds, nothing is slept
$fake->websiteFetcher->calls();
```

A request without a scripted response throws `LogicException` instead of reaching the network. `FakeAlbertHeijn` takes the Config named arguments in its second argument for options such as `readAttempts`. Factories: `ProductFactory::make()` (a `Product`), `::card()` (a raw search card), `::graphql()` (a raw `product(id:)` result), `ProductPageFactory`, `TokenSetFactory`.

`FakeTransport` and `FakeWebsiteFetcher` are also usable on their own: pass them as `Config(transport: ..., websiteFetcher: ...)`.

## This package's tests

```bash
composer test            # Unit suite: no network, the website fetcher test runs a fake curl shell script
composer test-coverage   # needs pcov or xdebug; CI enforces at least 85%
composer test-live       # opt-in live tests
```

The suite covers authentication and token stores, the transport and its resilience rules (exact sleep sequences, writes never replayed, long `Retry-After` returned not slept, one token refresh, malformed responses, secrets absent from errors and debug output), catalogue, basket (including order protection), favourites, account, recipes, categories, stores, delivery, search, Bonus promotions, the options objects, the GraphQL documents, the website client and parser, the curl fetcher, configuration, the fakes and the golden files.

### Fixtures

`tests/Fixtures/` holds sanitised public captures: `search.json`, `category.json`, `bonus.json`, `recipe.json`, `category.html` and the legacy REST `detail.json`, plus `tests/Fixtures/ah-2026-12/`: real anonymous API responses captured on 2026-12-07 (product detail, recipes, taxonomy, Bonus promotions, stores, delivery, search, cross-sells), one fixture-backed test per method. Every fixture must round-trip through `Json::decode()` and `CanonicalJson::encode()` byte for byte.

### Golden files

`golden/` contains canonical JSON produced from the fixtures through the real client: `product-page.json`, `product-category-page.json`, `product-detail.json` (from `product-129400.json`), `bonus-periods.json`, `recipe.json`, `page-result.json`, `recipe-search.json`, `recipe-detail.json`, `taxonomy-tree-6401.json`, `store-search.json`, `bonus-promotions.json` and `search-suggestions.json`. Keys are in output order, 2-space indent, UTF-8 with unescaped slashes and unicode (also U+2028 and U+2029), floats keep their zero fraction, trailing newline. `GoldenTest` asserts that the implementation reproduces them byte for byte. The Go and Rust packages produce the same files; regenerate with `composer golden` only for an intended change.

### Live tests

Live tests are opt-in and never run by default:

```bash
AH_LIVE_TESTS=1 vendor/bin/phpunit --testsuite=Live      # or: composer test-live
```

They read public data only (search, product details and discovery, recipes, categories, Bonus promotions, stores, delivery availability, search, best-effort website scraping) and validate every GraphQL document of the SDK, mutations included, with the root field skipped (`@skip(if: true)`), so nothing is executed or changed. No credentials are read from the repository or the environment.
