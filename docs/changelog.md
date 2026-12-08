---
title: Changelog
weight: 7
---

# Changelog

All notable changes to `albert-heijn-php` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## Unreleased

### Added

- `products()->get()` now uses the GraphQL `product(id:)` query (the REST detail endpoint is gone) and maps it to `Product`; `many()` makes one REST request; new `tradeItem()`, `crossSells()`, `alternatives()`, `otherSorts()` and `convertId()`.
- API-based `recipes()`: `search(RecipeSearchOptions)`, `get($idOrUrl)`, `suggest()`, `related()`, `forProduct()` and `ingredientProducts()`.
- `categories()`: `topLevel()`, `tree()`, `byName()`, `path()` and `products()`.
- `bonus()->promotions(BonusPromotionOptions)` and `bonus()->categories()`.
- `stores()` (`search(StoreQuery)`, `get()`, `suggestLocations()`), read-only `delivery()` (`address()`, `slots(DeliveryAddress)`) and `search()` (`suggest()`, `products(SearchProductsOptions)`).
- Options objects validated in their constructors; GraphQL lookups by id report `not_found`; HTTP 400 from `/graphql` is reason `graphql`.
- Golden files `recipe-search.json`, `recipe-detail.json`, `taxonomy-tree-6401.json`, `store-search.json`, `bonus-promotions.json` and `search-suggestions.json`; real API captures in `tests/Fixtures/ah-2026-12/`.
- `FakeAlbertHeijn::seedProducts()`; `ProductFactory::graphql()` follows the new query shape.

### Changed

- `recipes()->search()` no longer returns URLs scraped from the website: it returns recipe summaries including `slug`. `recipes()->get()` takes an id or URL and returns the API recipe instead of schema.org JSON-LD.
- `Product` mapping from GraphQL: nutri score, bonus fields, category and description come from the new selection set (the field list is unchanged).
- `CanonicalJson` also leaves U+2028 and U+2029 unescaped.
- The website scraper (`website()`) is documented as best effort: AH blocks most page requests.

## 0.1.0 - Unreleased

### Added

- Unofficial client for Albert Heijn's mobile API (`https://api.ah.nl`): product search, product details (GraphQL `product(id:)`), batch lookup and lazy pagination, Bonus periods and sections, basket (get, add, set quantity, remove, add many), favourite lists, receipts, member profile and active order.
- Order protection: `Basket::addChecked()`, `Basket::setQuantityChecked()` and the pure `Basket::assertNoOrderContext()` refuse to change a basket that is linked to an order (reason `order_protected`).
- Best-effort website scraping for recipes and public pages through `curl-impersonate` (`WebsiteClient`, `PageParser`, `Recipes`).
- Authentication without passwords: login URL, one-time code exchange, refresh-token import, rotating refresh tokens, per-profile clients via `forProfile()`.
- Token stores: in-memory, file (`0700`/`0600`, atomic writes) and PSR-16, plus an optional `LockerInterface` hook for shared stores.
- Resilience: bounded read retries, `Retry-After` handling (seconds and HTTP dates), writes are never replayed, one token refresh per rejected read, injectable clock.
- A single error type, `AhException`, with a `Reason`, optional HTTP status, `retryAfter` and `outcomeUnknown`.
- Pluggable `TransportInterface` (Guzzle by default), `WebsiteFetcherInterface`, `TokenStoreInterface` and `ClockInterface`.
- `Testing\FakeAlbertHeijn` with a scripted transport, website fetcher, clock and factories.
- Canonical JSON serialisation and `golden/` files shared with the Go and Rust ports.
