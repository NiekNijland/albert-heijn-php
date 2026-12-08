# AGENTS.md

Unofficial PHP client for Albert Heijn's mobile API (`https://api.ah.nl`) and public website (`https://www.ah.nl`). Framework-agnostic. PHP 8.4+, PSR-4 autoloading, PHPStan level 8 plus strict-rules, Laravel Pint formatting, Rector. Read and basket/favourite-list writes only: no checkout, payment, order placement, delivery booking, arbitrary GraphQL or arbitrary URL fetch. Unsupported operations are not guessed.

The package follows the cross-language SDK spec shared with the Go and Rust ports (`ah-go`, `ah-rust`). Behaviour, wire details, error reasons and `golden/` must stay identical; idioms differ.

## Build & Run Commands

```bash
composer install
composer test              # Unit suite (default, no network, no processes except a fake curl script)
composer test-coverage     # Unit suite with coverage (needs pcov or xdebug); the gate is 85%
composer test-live         # Opt-in live tests (sets AH_LIVE_TESTS=1), public data only
composer golden            # Regenerate golden/*.json from the fixtures (intended changes only)
composer format            # Pint (alias: composer pint)
composer analyse           # PHPStan level 8 + strict rules, src/ only
composer rector            # Rector (deadCode, codeQuality, typeDeclarations)
composer codestyle         # Rector + Pint + PHPStan
composer validate --strict
vendor/bin/phpunit tests/Unit/Resource/BasketTest.php --filter test_checked_changes
```

## Project Structure

```
src/
  AlbertHeijn.php           # Client: one accessor per resource, forProfile()
  Config.php                # Options and injectables; invalid values fail with reason `configuration`
  Auth/                     # Authentication, TokenStoreInterface, InMemory/File/Psr16 stores, LockerInterface, TokenSerializer
  Data/                     # Product, ProductPage, TokenSet, PageResult (typed values) and the validated options objects (SearchOptions, RecipeSearchOptions, BonusPromotionOptions, StoreQuery, SearchProductsOptions, DeliveryAddress)
  Graphql/                  # Documents: every read-only GraphQL document (selection sets are contract)
  Exception/                # AhException (the only error type) and the Reason enum
  Http/                     # TransportInterface, GuzzleTransport, ApiTransport (retries, mapping), ApiClient (tokens, GraphQL), RetryAfter
  Resource/                 # Products, Recipes, Categories, Bonus, Stores, Delivery, Search, Basket, FavoriteLists, Account
  Website/                  # WebsiteFetcherInterface, CurlImpersonateFetcher, WebsiteClient, PageParser
  Support/                  # ClockInterface, SystemClock, Json, CanonicalJson, Input (validation), KeyedLock, ProfileName
  Testing/                  # FakeAlbertHeijn, FakeTransport, FakeWebsiteFetcher, FakeClock, factories (shipped with the package)
tests/
  Fixtures/                 # Sanitised public captures (search, category, bonus, recipe, REST detail, category.html) and ah-2026-12/ (real GraphQL and REST captures of 2026-12-07)
  GoldenCases.php           # Produces the golden files through the real client; used by GoldenTest and scripts/generate-golden.php
  Unit/                     # Mirrors src/
  Integration/              # Live tests (opt-in)
golden/                     # Canonical JSON shared byte-for-byte with the Go and Rust ports
docs/                       # introduction, installation-and-setup, usage, login-flow, resilience, testing, changelog
```

## Code Style Guidelines

- Every PHP file starts with `<?php`, a blank line and `declare(strict_types=1);`.
- Root namespace `NiekNijland\AlbertHeijn\`, tests `NiekNijland\AlbertHeijn\Tests\`. All classes imported with `use`, no inline FQCNs, no aliasing.
- Pint laravel preset: `'a'.$b` concatenation without spaces, `new Foo` without parentheses when there are no arguments, trailing commas, `static fn` for arrow functions that do not use `$this`.
- Native types everywhere; docblocks only for array shapes, generics and `@throws` on interfaces. `readonly` classes for value objects, `final` classes unless an extension point is intended. Interfaces end in `Interface`.
- Only `public` and `private`; no `protected`.
- No suppressions (`@phpstan-ignore`, baseline) without a reason in the same line.

## Error Handling

- One error type: `AhException` with `reason` (`Reason` enum), `message`, optional `status`, optional `retryAfter` (seconds) and `outcomeUnknown`. Invalid caller input is `Reason::InvalidArgument`, raised before any I/O.
- HTTP mapping: 401 `authentication`, 403 `access_denied`, 404 `not_found`, 429 `rate_limited`, other non-2xx `upstream`. GraphQL `errors` fail the whole call; `UNAUTHENTICATED|UNAUTHORIZED|FORBIDDEN` map to `authentication`, anything else to `graphql`.
- Messages never contain response bodies, headers, tokens or URLs with secrets, and no previous exception is chained (Guzzle exceptions embed the request). Keep it that way.
- Malformed upstream data is `invalid_response`, never a partial result. For writes it sets `outcomeUnknown`.

## Resilience Rules (do not weaken)

- Reads (`safe`): up to `readAttempts` (default 2, clamped 1-3). Connection errors retry after `250ms x attempt`; 429/5xx retry only when `Retry-After` is absent or at most 2 seconds, sleeping `Retry-After` (default 1 second). Longer values are returned in the error and never slept.
- Writes are never replayed: exactly one attempt on any failure. A 401 on a write invalidates the token and fails; only the next explicit call refreshes.
- A 401 or GraphQL `UNAUTHENTICATED/UNAUTHORIZED` on a read invalidates that exact access token and refreshes once.
- Time goes through `ClockInterface`; tests use `Testing\FakeClock` and assert exact sleep sequences. Never call `sleep()` directly.
- Redirects from the API are not followed. Website redirects are followed only to validated `https://www.ah.nl` pages (4 fetches maximum).

## Wire Details

- Allowed API paths: `^/(?:mobile-auth/|mobile-services/|graphql$)[a-zA-Z0-9/_.-]*$`. GET sends a query string (RFC 3986), POST sends JSON; empty GraphQL variables serialise as `{}`.
- The GraphQL documents are part of the contract. Do not reformat field selections.
- `products->get()` uses GraphQL `product(id:)`; the REST detail endpoint is dead. `many()` is one REST request (`ids` repeated, `sortOn=INPUT_PRODUCT_IDS`). Recipes, categories, stores, delivery and search extras are GraphQL reads (`Graphql\Documents`), anonymous-capable. A null root or `data: null` of a lookup by id is `not_found`; HTTP 400 from `/graphql` and other GraphQL errors are `graphql`.
- `delivery()` is read-only: never add a mutation that books or reserves a slot.
- The website scraper is best effort: AH answers 403 to most page requests. It stays, documented as such; do not try to get around the block. Recipes no longer use it.
- `curl-impersonate` receives its configuration on stdin (`--config -`), never in argv. Values containing CR, LF or NUL are rejected. Proxy environment variables are cleared for the child.

## Serialisation

- Generic JSON values are PHP arrays in AH's key order. `Support\Json::decode()` keeps empty JSON objects as `stdClass`, so `{}` is not confused with `[]`.
- `Support\CanonicalJson` is the format of `golden/`: 2-space indent, unescaped slashes and unicode (also U+2028/U+2029), floats keep their zero fraction, trailing newline.
- `TokenSet` never serialises or prints secrets (`[redacted]`).

## Test Conventions

- Extend `PHPUnit\Framework\TestCase`; `test_snake_case` method names; prefer `assertSame`.
- Use `Testing\FakeAlbertHeijn` and the `AhAssertions` trait (`assertAhError(Reason, callable)`); no Mockery.
- Never run live tests in the default suite. They need `AH_LIVE_TESTS=1`, read public data only, and send mutations with their root field skipped.
- Fixtures are sanitised public captures. Never commit real names, addresses, account ids, tokens or receipts.

## CI

- **Code Style**: Rector -> Pint -> PHPStan (auto-commits formatting fixes).
- **Tests**: PHPUnit unit suite on PHP 8.4 and 8.5, prefer-lowest and prefer-stable, plus the 85% coverage gate.
- **Live Tests**: weekly and manual, public data only.
- **Release**: a `v*` tag creates a GitHub Release from the matching `CHANGELOG.md` section.
