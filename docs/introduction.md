---
title: Introduction
weight: 1
---

Unofficial PHP client for Albert Heijn's mobile API (`https://api.ah.nl`) and public website. It is not affiliated with Albert Heijn.

- Reads the product catalogue (search, details with trade item data, batch lookup, lazy pagination), Bonus periods and sections, and, for a connected account, the basket, favourite lists, receipts, member profile and active order.
- Writes only to the basket and to favourite lists. There is no checkout, payment, order placement, delivery booking, arbitrary GraphQL or arbitrary URL fetch.
- Connects accounts without a password: the one-time code of AH's app login flow is exchanged for rotating refresh tokens, per named profile ([Login flow](login-flow.md)).
- Retries reads in a bounded way, never replays writes, and reports whether the outcome of a failed write is unknown ([Resilience](resilience.md)).
- Pluggable HTTP transport, website fetcher, token store and clock, so tests never need the network ([Testing](testing.md)).
- Order protection: `Basket::addChecked()` and `setQuantityChecked()` refuse to change a basket that is linked to an order.

```php
use NiekNijland\AlbertHeijn\AlbertHeijn;
use NiekNijland\AlbertHeijn\Data\SearchOptions;

$ah = new AlbertHeijn;
$page = $ah->products()->search(new SearchOptions(query: 'melk', size: 3));

echo $page->products[0]->title;
```

This is the PHP member of three packages that share one behaviour: `albert-heijn-php`, `ah-go` and `ah-rust`. Field names, error reasons, validation bounds and the `golden/` files are identical; idioms differ.

## Idioms and deviations from the shared specification

| Specification | PHP |
|---|---|
| `Transport`, `TokenStore`, `WebsiteFetcher`, `Locker`, clock | `TransportInterface`, `TokenStoreInterface`, `WebsiteFetcherInterface`, `LockerInterface`, `ClockInterface` (the `*Interface` suffix of the house style) |
| Error `reason` string | `AhException::$reason` is the `Reason` enum; `$reason->value` is the snake_case string |
| `invalid_argument` | `AhException` with `Reason::InvalidArgument`, not PHP's `InvalidArgumentException` |
| Mutex per profile | PHP runs one call at a time, so the in-process lock is a re-entrancy guard: a second entry for the same profile (for example from a Fiber inside a custom transport) fails fast with `token_busy` instead of waiting |
| Cart lock contention | Reason `token_busy` with the message "Another cart operation is running. Read the basket before retrying." (the specification has no separate reason) |
| `retryAfter` of the website fetcher | `WebsiteResponse::$retryAfter` is the raw header value; `WebsiteClient` parses it with the injected clock |
| "Not connected" message | "This AH profile is not connected. Log in or import a refresh token first." (no framework command is referenced) |
| `TokenSet::usable()` | `usable(int $now)` takes the current unix time |
| Generic JSON values | PHP arrays in AH's key order; an empty JSON object decodes to an empty `stdClass` so that it survives re-encoding as `{}` |
| Cookie jar | The `WebsiteFetcherInterface` receives the path of a private cookie jar that is shared by all hops and retries of one `page()` call |
| Redirect budget | `page()` performs at most 4 fetches; a fourth redirect response ends with reason `redirect` |
| `Product` from `product(id:)` | Mapped as in the findings document: `nutriScore` is the letter of the `NUTRISCORE_x` icon, `isBonus` is "a discount is present", `bonusDescription` is `discount.description`, `description` is `summary` (trimmed, no other normalisation), `category` is the first `taxonomyPath` name (else the text before `/` in `category`), `imageUrl` is the large `imagePack` rendition of the first image if it is an `https://static.ah.nl` URL, `unit` is `salesUnitSize`, `isSponsored` and `ageRestricted` are true only when the source is `true`, `availableOnline` is `online.status === "AVAILABLE"`, `previousPriceCents` is `priceV2.was` (equal to the price without a promotion) |
| `products.many` | One REST request with repeated `ids` parameters and `sortOn=INPUT_PRODUCT_IDS`; cards are mapped like search results, so `tradeItem` is `null` |
| Phase 2 results | Generic JSON: the value of the GraphQL root field (for example the `recipeSearchV2` object, the `storesSearch` object, the flat `productTaxonomyById` list). `categories()->products()` returns a typed `ProductPage` because it is the REST search with a category filter |
| Phase 2 lookups | A null root field or `data: null` (with or without "Subgraph errors redacted") for `product`, `recipe`, `storesInformation` is `not_found`; so are an empty `productTaxonomyById`/`ByName` list and a null `productConvertId`. Any other GraphQL error, and HTTP 400 from `/graphql`, is `graphql` |
| GraphQL variables beyond the findings | `recipes()->search` declares `filters`, `sortBy` and `sortOrder` variables in addition to the findings' `text`, `start`, `size`; `stores()->search` adds `$s` for `start`; `crossSells` passes `productId`, `limit`, `offset` as three `Int!` variables because the input type name is unknown. Documents for operations the findings give only as one-liners (`recipeAutoSuggestions`, `productAlternatives`, `storesInformation`, ...) are composed from the captured fixtures' field lists |
| Phase 2 defaults and bounds not fixed by the findings | `crossSells` limit 1-50 (default 10), `alternatives` size 1-100 (default 10), `ingredientProducts` servings 1-100, recipe search size 1-100 (default 10), `start` offsets 0 or more, `categories()->path` at most 20 distinct product ids, store `limit` 1-50 (default 10), `search()->products` size 1-40 (default 20) and sorts `RELEVANCE` or `PRICE_LOW_HIGH` (the only verified values), category slug `^[a-z0-9]+(-[a-z0-9]+)*$`, promotion and segment types upper-case tokens |
| Recipe id or URL | `recipes()->get` accepts an integer or a URL or path of the form `/allerhande/recept/R-R<id>[/slug]` on `www.ah.nl` or `ah.nl`; a numeric string is `invalid_argument` |
| Postal codes | `^[1-9][0-9]{3}\s?[A-Za-z]{2}$`, sent upper-case without a space (`1012JS`) |
| `delivery()` | The house number addition is sent as `houseNumberExtra` (the field name of the response; not verified live as an input field) |
| `recipe.json` golden | Kept: it is the website scraper's JSON-LD output, now produced with `website()->page()->recipes[0]` because `recipes()->get()` is API based |

## Not supported on purpose

Checkout, payment, order placement, delivery slot booking, order history mutation, password login, importing browser cookies, and any endpoint that is not listed in [Usage](usage.md).
