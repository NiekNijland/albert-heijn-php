<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Resource;

use Generator;
use NiekNijland\AlbertHeijn\Data\Product;
use NiekNijland\AlbertHeijn\Data\ProductPage;
use NiekNijland\AlbertHeijn\Data\SearchOptions;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Graphql\Documents;
use NiekNijland\AlbertHeijn\Http\Request;
use NiekNijland\AlbertHeijn\Http\Response;
use NiekNijland\AlbertHeijn\Testing\FakeAlbertHeijn;
use NiekNijland\AlbertHeijn\Testing\FakeTransport;
use NiekNijland\AlbertHeijn\Testing\ProductFactory;
use NiekNijland\AlbertHeijn\Testing\ProductPageFactory;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use NiekNijland\AlbertHeijn\Tests\GoldenCases;
use PHPUnit\Framework\TestCase;
use stdClass;

final class ProductsTest extends TestCase
{
    use AhAssertions;

    private const SEARCH = '/mobile-services/product/search/v2';

    public function test_search_returns_product_cards_and_upstream_pagination_for_the_anonymous_profile(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on(self::SEARCH, new Response(200, GoldenCases::fixture('search.json')));

        $page = $fake->client()->products()->search(new SearchOptions(query: 'melk', size: 2));

        $this->assertSame(455, $page->totalPages);
        $this->assertSame(582865, $page->products[0]->id);
        $this->assertSame(510, $page->products[0]->priceCents);
        $this->assertTrue($page->hasNextPage());
        $this->assertStringStartsWith('https://static.ah.nl/', (string) $page->products[0]->imageUrl);
        $request = $fake->transport->requests()[0];
        $this->assertSame('GET', $request->method);
        $this->assertStringEndsWith(self::SEARCH.'?query=melk&page=0&size=2&sortOn=RELEVANCE', $request->url);
        $this->assertSame('Bearer fake-anonymous-token', $request->header('Authorization'));
    }

    public function test_search_defaults_and_optional_filters_are_sent(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->seedSearch([]);
        $fake->seedSearch([]);

        $fake->client()->products()->search();
        $fake->client()->products()->search(new SearchOptions('kaas', 1, 5, 6401, 'PRICELOWHIGH', 'AH Biologisch'));

        $this->assertStringEndsWith('?query=&page=0&size=30&sortOn=RELEVANCE', $fake->transport->requests()[0]->url);
        $this->assertStringEndsWith('?query=kaas&page=1&size=5&sortOn=PRICELOWHIGH&taxonomyId=6401&brand=AH%20Biologisch', $fake->transport->requests()[1]->url);
    }

    public function test_search_rejects_malformed_pages(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on(self::SEARCH, Response::json(['products' => []]), Response::json([['x']]));

        $this->assertAhError(Reason::InvalidResponse, static fn (): ProductPage => $fake->client()->products()->search());
        $this->assertAhError(Reason::InvalidResponse, static fn (): ProductPage => $fake->client()->products()->search());
    }

    public function test_get_uses_the_graphql_product_query_including_trade_item_data(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/graphql', GoldenCases::capture('product-129400.json'));

        $product = $fake->client()->products()->get(129400);

        $this->assertSame('AH Avocado eetrijp', $product->title);
        $this->assertSame('08710400388142', $product->tradeItem['gtin'] ?? null);
        $this->assertCount(1, $fake->transport->requests());
        $request = $fake->transport->requests()[0];
        $this->assertSame('POST', $request->method);
        $body = FakeTransport::body($request);
        $this->assertSame(['productId' => 129400], $body['variables']);
        $this->assertSame(Documents::PRODUCT_DETAIL, $body['query']);
        $this->assertStringStartsWith('query ProductDetail($productId: Int!) {', (string) $body['query']);
        $this->assertSame('Bearer fake-anonymous-token', $request->header('Authorization'));
    }

    public function test_an_unknown_product_is_not_found_in_every_shape_a_h_uses(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/graphql', GoldenCases::capture('product-missing-error.json'));
        $fake->seedProduct(null)->graphql(['other' => 1])->graphql(['product' => ['id' => 1]]);

        $products = $fake->client()->products();
        $real = $this->assertAhError(Reason::NotFound, static fn (): Product => $products->get(2_000_000_000));
        $nullRoot = $this->assertAhError(Reason::NotFound, static fn (): Product => $products->get(1));
        $this->assertSame('AH did not return the requested item.', $real->getMessage());
        $this->assertSame('AH did not return the requested product.', $nullRoot->getMessage());
        $this->assertAhError(Reason::NotFound, static fn (): Product => $products->get(1));
        $this->assertAhError(Reason::InvalidResponse, static fn (): Product => $products->get(1));
    }

    public function test_get_rejects_invalid_ids_before_any_request(): void
    {
        $fake = new FakeAlbertHeijn;

        foreach ([0, -5, 2_147_483_648] as $id) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): Product => $fake->client()->products()->get($id));
        }

        $this->assertSame([], $fake->transport->requests());
    }

    public function test_many_makes_one_rest_request_with_repeated_ids_and_keeps_the_order(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/mobile-services/product/search/v2/products', new Response(200, GoldenCases::fixture('ah-2026-12/rest-products-by-ids.json')));

        $products = $fake->client()->products()->many([582865, 1525, 582865, 129400, 999999999]);

        $this->assertSame([582865, 1525, 129400], array_map(static fn (Product $product): int => $product->id, $products));
        $this->assertSame(539, $products[0]->priceCents);
        $this->assertNull($products[0]->tradeItem);
        $this->assertCount(1, $fake->transport->requests());
        $request = $fake->transport->requests()[0];
        $this->assertSame('GET', $request->method);
        $this->assertStringEndsWith('/mobile-services/product/search/v2/products?ids=582865&ids=1525&ids=129400&ids=999999999&sortOn=INPUT_PRODUCT_IDS', $request->url);
    }

    public function test_many_with_no_ids_makes_no_request_and_an_empty_answer_yields_an_empty_list(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->seedProducts([]);

        $this->assertSame([], $fake->client()->products()->many([]));
        $this->assertSame([], $fake->transport->requests());
        $this->assertSame([], $fake->client()->products()->many([7]));
        $this->assertCount(1, $fake->transport->requests());
    }

    public function test_many_rejects_a_malformed_answer(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->respond('/mobile-services/product/search/v2/products', ['products' => []]);

        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $fake->client()->products()->many([1]));
    }

    public function test_many_validates_before_any_request(): void
    {
        $fake = new FakeAlbertHeijn;
        $products = $fake->client()->products();

        foreach ([range(1, 21), [1, 0], [1, '2'], [1.5], [-1], ['a' => 1]] as $ids) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): array => $products->many($ids));
        }

        $this->assertSame([], $fake->transport->requests());
        $fake->seedProducts([ProductFactory::card(1)]);
        $this->assertCount(1, $products->many([1, 1]));
        $this->assertStringEndsWith('?ids=1&sortOn=INPUT_PRODUCT_IDS', $fake->transport->requests()[0]->url);
    }

    public function test_trade_item_returns_the_raw_object_or_null_for_virtual_bundles(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->graphql(['product' => ['tradeItem' => ['gtin' => '08710400388142', 'contents' => new stdClass]]])->graphql(['product' => ['tradeItem' => null]]);
        $products = $fake->client()->products();

        $tradeItem = $products->tradeItem(129400);

        $this->assertSame('08710400388142', $tradeItem['gtin'] ?? null);
        $this->assertNull($products->tradeItem(582865));
        $body = FakeTransport::body($fake->transport->requests()[0]);
        $this->assertSame(Documents::PRODUCT_TRADE_ITEM, $body['query']);
        $this->assertSame(['productId' => 129400], $body['variables']);
        $this->assertStringContainsString('tradeItem {', Documents::PRODUCT_TRADE_ITEM);
    }

    public function test_trade_item_of_an_unknown_product_is_not_found(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/graphql', GoldenCases::capture('product-missing-error.json'));
        $fake->seedProduct(null);

        $this->assertAhError(Reason::NotFound, static fn (): ?array => $fake->client()->products()->tradeItem(2_000_000_000));
        $this->assertAhError(Reason::NotFound, static fn (): ?array => $fake->client()->products()->tradeItem(1));
    }

    public function test_cross_sells_alternatives_and_other_sorts_return_the_raw_answers(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/graphql', GoldenCases::capture('productCrossSellsV2.json'), GoldenCases::capture('productAlternatives.json'), GoldenCases::capture('productOtherSorts.json'));
        $products = $fake->client()->products();

        $crossSells = $products->crossSells(129400, 4);
        $alternatives = $products->alternatives(1525, 5);
        $sorts = $products->otherSorts(1525);

        $this->assertSame('TransformerModelWithCategory', $crossSells['model']['name'] ?? null);
        $this->assertCount(4, $crossSells['products']);
        $this->assertCount(3, $alternatives['products']);
        $this->assertSame(['id' => 594895, 'title' => 'AH Halfvolle zuiveldrink', 'salesUnitSize' => '1 l'], $sorts[0]);
        $variables = array_map(static fn (Request $request): mixed => FakeTransport::body($request)['variables'], $fake->transport->requests());
        $this->assertSame([['productId' => 129400, 'limit' => 4, 'offset' => 0], ['productId' => 1525, 'size' => 5], ['productId' => 1525]], $variables);
    }

    public function test_discovery_calls_validate_before_any_request(): void
    {
        $fake = new FakeAlbertHeijn;
        $products = $fake->client()->products();

        $this->assertAhError(Reason::InvalidArgument, static fn (): array => $products->crossSells(0));
        $this->assertAhError(Reason::InvalidArgument, static fn (): array => $products->crossSells(1, 51));
        $this->assertAhError(Reason::InvalidArgument, static fn (): array => $products->alternatives(1, 0));
        $this->assertAhError(Reason::InvalidArgument, static fn (): array => $products->alternatives(1, 101));
        $this->assertAhError(Reason::InvalidArgument, static fn (): array => $products->otherSorts(-1));
        $this->assertAhError(Reason::InvalidArgument, static fn (): int => $products->convertId(0));
        $this->assertAhError(Reason::InvalidArgument, static fn (): ?array => $products->tradeItem(0));
        $this->assertSame([], $fake->transport->requests());
    }

    public function test_discovery_calls_reject_malformed_answers(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->graphql(['productCrossSellsV2' => null])->graphql(['productAlternatives' => [1]])->graphql(['productOtherSorts' => ['x']]);
        $products = $fake->client()->products();

        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $products->crossSells(1));
        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $products->alternatives(1));
        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $products->otherSorts(1));
    }

    public function test_convert_id_returns_the_webshop_id(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->graphql(['productConvertId' => 129400])->graphql(['productConvertId' => null])->graphql(['productConvertId' => '1']);
        $products = $fake->client()->products();

        $this->assertSame(129400, $products->convertId(571118));
        $this->assertSame(['sourceId' => 571118], FakeTransport::body($fake->transport->requests()[0])['variables']);
        $this->assertAhError(Reason::NotFound, static fn (): int => $products->convertId(1));
        $this->assertAhError(Reason::InvalidResponse, static fn (): int => $products->convertId(1));
    }

    public function test_iteration_deduplicates_sponsored_products_and_filters_bonus_within_the_scan(): void
    {
        $fake = new FakeAlbertHeijn;
        $first = ProductFactory::card(1, 'Melk', 1.99, true);
        $second = ProductFactory::card(2, 'Brood', 1.49);
        $third = ProductFactory::card(3, 'Eieren', 2.59, true);
        $fake->transport->on(self::SEARCH,
            Response::json(ProductPageFactory::payload([$first, $second], 0, 2, 4, 2)),
            Response::json(ProductPageFactory::payload([$first, $third], 1, 2, 4, 2)),
        );

        $products = iterator_to_array($fake->client()->products()->iterate(new SearchOptions(size: 2), maxPages: 5, bonusOnly: true), false);

        $this->assertSame([1, 3], array_map(static fn (Product $product): int => $product->id, $products));
        $this->assertCount(2, $fake->transport->requests());
        $this->assertStringContainsString('page=1', $fake->transport->requests()[1]->url);
    }

    public function test_iteration_is_lazy_and_bounded_by_max_pages(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->always(self::SEARCH, static fn (): Response => Response::json(ProductPageFactory::payload([ProductFactory::card(random_int(1, 1_000_000))], 0, 1, 99, 99)));
        $iterator = $fake->client()->products()->iterate(new SearchOptions(page: 4, size: 1), maxPages: 3);

        $this->assertSame([], $fake->transport->requests(), 'nothing may be fetched before iteration starts');
        $iterator->current();
        $this->assertCount(1, $fake->transport->requests());

        iterator_to_array($iterator, false);
        $this->assertCount(3, $fake->transport->requests());
        $this->assertStringContainsString('page=4', $fake->transport->requests()[0]->url);
        $this->assertStringContainsString('page=6', $fake->transport->requests()[2]->url);
    }

    public function test_iteration_stops_at_the_last_page_and_at_an_empty_page(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on(self::SEARCH,
            Response::json(ProductPageFactory::payload([ProductFactory::card(1)], 0, 1, 1, 1)),
            Response::json(ProductPageFactory::payload([], 0, 1, 0, 9)),
        );

        $this->assertCount(1, iterator_to_array($fake->client()->products()->iterate(new SearchOptions), false));
        $this->assertCount(1, $fake->transport->requests());
        $this->assertSame([], iterator_to_array($fake->client()->products()->iterate(new SearchOptions), false));
        $this->assertCount(2, $fake->transport->requests());
    }

    public function test_iteration_validates_the_page_budget_immediately(): void
    {
        $fake = new FakeAlbertHeijn;

        foreach ([0, 101, -1] as $maxPages) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): Generator => $fake->client()->products()->iterate(new SearchOptions, $maxPages));
        }

        $this->assertSame([], $fake->transport->requests());
    }
}
