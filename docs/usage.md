---
title: Usage
weight: 3
---

All methods throw `AhException` on failure ([Resilience](resilience.md) lists the reasons). Invalid input is rejected with `Reason::InvalidArgument` before any request is sent.

## Profiles

`new AlbertHeijn` is bound to the `anonymous` profile, which can only read public data. `forProfile($name)` returns a new client bound to another profile and never changes the original:

```php
$ah = new AlbertHeijn;
$personal = $ah->forProfile('personal');   // names match ^[a-zA-Z0-9_-]{1,64}$
```

Account operations on `anonymous` fail with reason `authentication`.

## Products

```php
use NiekNijland\AlbertHeijn\Data\SearchOptions;

$page = $ah->products()->search(new SearchOptions(query: 'melk', page: 0, size: 30, taxonomyId: null, sort: 'RELEVANCE', brand: null));
$page->products;        // list<Product>
$page->hasNextPage();   // pages are zero-based: number + 1 < totalPages
$page->filters;         // raw filter definitions
$page->categories;      // raw taxonomy nodes

$product = $ah->products()->get(129400);   // GraphQL; reason not_found when AH has no such product
$product->priceCents;                      // integer cents, null when AH sends no price
$product->tradeItem;                       // raw trade item data (ingredients, allergens, nutrition, ...)
$product->url();                           // https://www.ah.nl/producten/product/wi129400

$ah->products()->many([129400, 4160]);     // at most 20 distinct ids, ONE request, input order, unknown ids skipped (no trade item data)

foreach ($ah->products()->iterate(new SearchOptions(query: 'melk'), maxPages: 5, bonusOnly: true) as $product) {
    // lazy; stops at the last page or the first empty page; products are emitted once
}

$ah->products()->tradeItem(129400);        // raw GraphQL trade item (GTIN, ingredients, allergens, nutrition); null for virtual bundles
$ah->products()->crossSells(129400, 10);   // {model, products}: complementary products
$ah->products()->alternatives(1525, 10);   // {products}: similar products
$ah->products()->otherSorts(1525);         // other pack sizes of the same product
$ah->products()->convertId(571118);        // hqId -> webshop id (129400); not_found when unknown
```

`Product` is mapped from the GraphQL `product(id:)` result: `nutriScore` from the `NUTRISCORE_x` icon, `isBonus` is "a discount is present" and `bonusDescription` its description, `description` is `summary`, `category` the first taxonomy node, the image the large `imagePack` rendition on `static.ah.nl` and `unit` is `salesUnitSize`. Fields without a source are `null` or `false`.

Sorts: `RELEVANCE`, `PRICEHIGHLOW`, `PRICELOWHIGH`, `TAXONOMY`, `NUTRISCORE`. Bounds: query up to 200 characters, page 0 or more, size 1-100, taxonomy id 1 or more, `maxPages` 1-100.

`Product` and `ProductPage` serialise with `json_encode()` to camelCase keys in declaration order; `Product` adds `url` and `currency: "EUR"`, `ProductPage` adds `hasNextPage`.

## Bonus

```php
$periods = $ah->bonus()->periods();                       // raw periods with their section names
$section = $ah->bonus()->section('Groente', '2026-09-14'); // date defaults to today in Europe/Amsterdam
```

Sections contain promotion groups, not necessarily individually purchasable products.

## Basket

```php
$basket = $personal->basket();

$basket->get();
$basket->add(129400, 1);          // increment; quantity 1-99
$basket->setQuantity(129400, 2);  // absolute; 0 removes
$basket->remove(129400);
$basket->addMany([['id' => 129400, 'quantity' => 1], ['id' => 4160, 'quantity' => 2]]); // 1-50 unique ids
```

Each change returns the new basket as a raw array. A change that AH does not confirm throws `mutation_rejected`; read the basket before trying again.

### Order protection

```php
$basket->addChecked(129400, 1);
$basket->setQuantityChecked(129400, 2);
Basket::assertNoOrderContext($basket->get());   // the pure check
```

The checked methods serialise per client and profile within the process, read the basket, require `summary.orderId` and `summary.state` to be present and `null` and `itemsInOrder` to be `null` or empty, and otherwise fail with reason `order_protected` before any write is sent. This is a precheck, not an atomic guarantee.

## Favourite lists

```php
$favorites = $personal->favorites();

$favorites->all();
$list = $favorites->create('Weekmenu');                 // name 1-100 characters
$favorites->addProduct($list['id'], 129400, 2);         // quantity 1-99
$items = $favorites->get($list['id'])['items'];
$favorites->removeItems($list['id'], [$items[0]['id']]); // list ITEM ids, not product ids; 1-50
```

Ids match `^[a-zA-Z0-9-]{1,100}$` and are upper-cased before sending.

## Account

```php
$personal->account()->profile();
$personal->account()->receipts(offset: 0, limit: 20);   // limit 1-100
$personal->account()->receipt('receipt-id');
$personal->account()->activeOrder();
```

Amounts are passed through exactly as AH sends them.

## Recipes

Recipes come from the mobile API (the Allerhande website is blocked for automated clients). Recipe ids are the numbers in `R-R<id>` recipe URLs.

```php
use NiekNijland\AlbertHeijn\Data\RecipeSearchOptions;

$result = $ah->recipes()->search(new RecipeSearchOptions(
    query: 'pasta',                                   // optional; no text lists all recipes
    filters: ['menugang' => ['voorgerecht']],         // group => values, groups are listed in the response
    sort: 'NEWEST', sortOrder: 'DESC',                // NEWEST, POPULAR or TOTAL_TIME; ASC or DESC
    start: 0, size: 10,                               // start is an item offset, size 1-100
));
$result['page'];                                      // ['total' => 2399, 'hasNextPage' => true]
$result['result'][0];                                 // summary: id, title, slug, time, rating, images, nutrition, ...

$recipe = $ah->recipes()->get(1303275);               // or a recipe URL; not_found for an unknown recipe
$recipe['ingredients']; $recipe['preparation']['steps']; $recipe['servings'];

$ah->recipes()->suggest('past');                      // search term completions
$ah->recipes()->related(1303275);                     // [{id, title}]
$ah->recipes()->forProduct(1525);                     // recipes that use a product
$ah->recipes()->ingredientProducts(1303275, servings: 8);   // ingredients mapped to products to buy; nothing is added to a basket
```

Ingredient texts can contain HTML entities (`&#189; tl zout`); decode them before display. `publishedAt` and `modifiedAt` are empty in search results and filled in `get()`.

## Categories

```php
$ah->categories()->topLevel();                 // [{id, name, slug}]
$ah->categories()->tree(6401);                 // flat list: the node first, then every descendant at any depth
$ah->categories()->byName('kaas');             // same shape, by slug
$ah->categories()->path([129400]);             // breadcrumb of the products, concatenated in input order
$ah->categories()->products(2390, new SearchOptions(size: 30));   // ProductPage, REST search with the category as filter
```

`parents` and `children` hold category ids, not objects; a node can have several parents and some children are missing from the list, so check before resolving them.

## Bonus promotions

```php
use NiekNijland\AlbertHeijn\Data\BonusPromotionOptions;

$ah->bonus()->promotions();                                              // the whole current week, all promotion types
$ah->bonus()->promotions(new BonusPromotionOptions(spotlight: true));    // the spotlight items
$ah->bonus()->promotions(new BonusPromotionOptions(promotionType: 'NATIONAL', periodStart: '2026-12-07', periodEnd: '2026-12-13'));
$ah->bonus()->promotions(new BonusPromotionOptions(id: '821736'));       // one group, including its products
$ah->bonus()->categories();
```

The week mixes `NATIONAL`, `INCENTIVE`, `ETOS`, `GALL`, `GALLCARD` and `AHONLINE` promotions; filter on `NATIONAL` for the AH bonus page. For multi-buy deals the price equals the normal price and the deal is in the labels.

## Stores and delivery

```php
use NiekNijland\AlbertHeijn\Data\StoreQuery;
use NiekNijland\AlbertHeijn\Data\DeliveryAddress;

$stores = $ah->stores()->search(new StoreQuery(postalCode: '1012 JS', limit: 3));          // ranked by distance (metres), 1-50 per page
$stores = $ah->stores()->search(new StoreQuery(latitude: 52.0919, longitude: 5.1229));
$ah->stores()->get(5606);                       // not_found for an unknown store
$ah->stores()->suggestLocations('Utrecht');     // place name -> coordinates

$address = $ah->delivery()->address('1506MA', 11);                 // {isComplete, isValid, isDeliveryAvailable, address}
$days = $ah->delivery()->slots(DeliveryAddress::fromAddressSearch($address));   // read-only availability, never books a slot
```

Slot timestamps are UTC. The address is personal data and is never logged by the SDK.

## Search

```php
use NiekNijland\AlbertHeijn\Data\SearchProductsOptions;

$ah->search()->suggest('melk');                // sections "Producten" and "Recepten"
$result = $ah->search()->products(new SearchProductsOptions('kaas', size: 20, brands: ['old-amsterdam'], bonusOnly: true, nutriScores: ['a', 'b']));
$result['totalFound']; $result['products']; $result['facets'];     // facets list the usable labels and values
```

`products()->search()` (REST) stays for plain searches; `search()->products()` adds server-side facets. Page size is at most 40.

## Website pages (best effort)

```php
$page = $ah->website()->page('/producten/6401/groente-aardappelen');
$page->title; $page->categories; $page->productIds; $page->recipes; $page->links;
```

Relative paths resolve against `https://www.ah.nl`. Every URL, including each redirect target, must be `https`, host `www.ah.nl`, without userinfo or port, and its path must be `/` or under `/producten`, `/zoeken`, `/allerhande`, `/bonus` or `/winkels`. At most 4 pages are fetched per call, then reason `redirect`. Status 429 is `rate_limited`, any other status other than 200 is `access_denied` (with `status` and `retryAfter`), and the content type must contain `text/html`.

`PageParser` reads HTML and JSON as data and never executes scripts: JSON-LD, React Flight chunks (`self.__next_f.push(...)`) and anchors. A title that is empty or contains "access denied", "just a moment", "captcha" or "robot" is an `access_denied` challenge.

AH currently blocks most of these requests with HTTP 403 and the SDK does not try to get around that, so treat this feature as best effort. Recipes and categories no longer depend on it.
