<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Resource;

use NiekNijland\AlbertHeijn\Data\BonusPromotionOptions;
use NiekNijland\AlbertHeijn\Data\DeliveryAddress;
use NiekNijland\AlbertHeijn\Data\SearchProductsOptions;
use NiekNijland\AlbertHeijn\Data\StoreQuery;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Graphql\Documents;
use NiekNijland\AlbertHeijn\Http\Request;
use NiekNijland\AlbertHeijn\Testing\FakeAlbertHeijn;
use NiekNijland\AlbertHeijn\Testing\FakeTransport;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use NiekNijland\AlbertHeijn\Tests\GoldenCases;
use PHPUnit\Framework\TestCase;

final class StoresDeliverySearchTest extends TestCase
{
    use AhAssertions;

    public function test_stores_search_by_postal_code_and_by_location(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/graphql', GoldenCases::capture('storesSearch-postalcode.json'), GoldenCases::capture('storesSearch-location.json'));
        $stores = $fake->client()->stores();

        $byPostalCode = $stores->search(new StoreQuery(postalCode: '1012 js', limit: 3, start: 2));
        $byLocation = $stores->search(new StoreQuery(latitude: 52.0919, longitude: 5.1229, limit: 2));

        $this->assertCount(3, $byPostalCode['result']);
        $this->assertSame(1097, $byPostalCode['pageInfo']['total']);
        $this->assertNotEmpty($byLocation['result']);
        $first = FakeTransport::body($fake->transport->requests()[0]);
        $this->assertSame(Documents::STORES_SEARCH, $first['query']);
        $this->assertSame(['f' => ['postalCode' => '1012JS'], 'l' => 3, 's' => 2], $first['variables']);
        $this->assertSame(['f' => ['location' => ['latitude' => 52.0919, 'longitude' => 5.1229]], 'l' => 2, 's' => 0], FakeTransport::body($fake->transport->requests()[1])['variables']);
    }

    public function test_store_information_and_location_suggestions(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/graphql', GoldenCases::capture('storesInformation-5606.json'), GoldenCases::capture('storesGeoLocationSuggestions.json'));
        $stores = $fake->client()->stores();

        $store = $stores->get(5606);
        $places = $stores->suggestLocations('Utrecht');

        $this->assertSame('Amsterdam Damrak', $store['name']);
        $this->assertSame('Utrecht, Netherlands', $places[0]['description']);
        $this->assertSame(['id' => 5606], FakeTransport::body($fake->transport->requests()[0])['variables']);
        $this->assertSame(['search' => 'Utrecht'], FakeTransport::body($fake->transport->requests()[1])['variables']);
    }

    public function test_an_unknown_store_is_not_found_and_input_is_validated(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->graphql(['storesInformation' => null])->respond('/graphql', ['data' => null, 'errors' => [['message' => 'x']]]);
        $stores = $fake->client()->stores();

        $this->assertAhError(Reason::NotFound, static fn (): array => $stores->get(1));
        $this->assertAhError(Reason::NotFound, static fn (): array => $stores->get(2));
        $this->assertAhError(Reason::InvalidArgument, static fn (): array => $stores->get(0));
        $this->assertAhError(Reason::InvalidArgument, static fn (): array => $stores->suggestLocations(' '));
        $this->assertAhError(Reason::InvalidArgument, static fn (): array => $stores->suggestLocations(str_repeat('a', 101)));
        $this->assertCount(2, $fake->transport->requests());
    }

    public function test_store_answers_must_be_well_formed(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->graphql(['storesSearch' => null])->graphql(['storesGeoLocationSuggestions' => 1]);

        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $fake->client()->stores()->search(new StoreQuery(postalCode: '1012JS')));
        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $fake->client()->stores()->suggestLocations('x'));
    }

    public function test_delivery_address_completes_an_address_and_slots_are_read_only(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/graphql', GoldenCases::capture('addressSearch.json'), GoldenCases::capture('orderDeliverySlots.json'));
        $delivery = $fake->client()->delivery();

        $result = $delivery->address('1506 MA', 11);
        $slots = $delivery->slots(DeliveryAddress::fromAddressSearch($result));

        $this->assertTrue($result['isDeliveryAvailable']);
        $this->assertCount(3, $slots);
        $this->assertNotEmpty($slots[0]['slots']);
        $address = FakeTransport::body($fake->transport->requests()[0]);
        $this->assertSame(Documents::ADDRESS_SEARCH, $address['query']);
        $this->assertSame(['a' => ['postalCode' => '1506MA', 'houseNumber' => 11, 'countryCode' => 'NLD']], $address['variables']);
        $request = FakeTransport::body($fake->transport->requests()[1]);
        $this->assertSame(Documents::DELIVERY_SLOTS, $request['query']);
        $this->assertSame(['a' => ['postalCode' => '1506MA', 'houseNumber' => 11, 'city' => 'ZAANDAM', 'street' => 'Provincialeweg', 'countryCode' => 'NLD']], $request['variables']);
        $this->assertStringNotContainsString('mutation', $request['query']);
        $this->assertStringNotContainsString('Reserve', $request['query']);
    }

    public function test_the_house_number_addition_is_sent_when_given(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->graphql(['addressSearch' => ['isValid' => false]])->graphql(['orderDeliverySlots' => []]);

        $fake->client()->delivery()->address('1506MA', 11, 'A');
        $this->assertSame([], $fake->client()->delivery()->slots(new DeliveryAddress('1506MA', 11, 'Provincialeweg', 'ZAANDAM', 'A')));

        $this->assertSame('A', FakeTransport::body($fake->transport->requests()[0])['variables']['a']['houseNumberExtra']);
        $this->assertSame('A', FakeTransport::body($fake->transport->requests()[1])['variables']['a']['houseNumberExtra']);
    }

    public function test_delivery_validates_input_and_answers(): void
    {
        $fake = new FakeAlbertHeijn;
        $delivery = $fake->client()->delivery();

        foreach ([['1506', 11, null], ['0506MA', 11, null], ['1506MA', 0, null], ['1506MA', 100_000, null], ['1506MA', 1, ' '], ['1506MA', 1, 'toolongaddition']] as [$postalCode, $number, $extra]) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): array => $delivery->address($postalCode, $number, $extra));
        }
        $this->assertSame([], $fake->transport->requests());

        $fake->graphql(['addressSearch' => null])->graphql([]);
        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $delivery->address('1506MA', 1));
        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $delivery->slots(new DeliveryAddress('1506MA', 1, 'Straat', 'Plaats')));
    }

    public function test_search_suggest_returns_the_sections(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/graphql', GoldenCases::capture('search-suggestions.json'));

        $sections = $fake->client()->search()->suggest('melk');

        $this->assertSame('Producten', $sections[0]['label']);
        $this->assertSame(Documents::SEARCH_SUGGESTIONS, FakeTransport::body($fake->transport->requests()[0])['query']);
        $this->assertSame(['query' => 'melk'], FakeTransport::body($fake->transport->requests()[0])['variables']);
    }

    public function test_search_products_sends_facets_and_returns_the_raw_result(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/graphql', GoldenCases::capture('searchProducts-brand.json'), GoldenCases::capture('searchProducts-bonus.json'));
        $search = $fake->client()->search();

        $brand = $search->products(new SearchProductsOptions('kaas', size: 5, brands: ['old-amsterdam']));
        $bonus = $search->products(new SearchProductsOptions('kaas', sort: 'PRICE_LOW_HIGH', bonusOnly: true, nutriScores: ['a', 'b', 'c'], diets: ['vegetarisch']));

        $this->assertGreaterThan(0, $brand['totalFound']);
        $this->assertArrayHasKey('products', $bonus);
        $first = FakeTransport::body($fake->transport->requests()[0]);
        $this->assertSame(Documents::SEARCH_PRODUCTS, $first['query']);
        $this->assertSame(['input' => ['query' => 'kaas', 'sortType' => 'RELEVANCE', 'searchInput' => ['page' => ['number' => 0, 'size' => 5], 'facets' => [['label' => 'product.brand.name', 'values' => ['values' => ['old-amsterdam']]]]]]], $first['variables']);
        $facets = FakeTransport::body($fake->transport->requests()[1])['variables']['input']['searchInput']['facets'];
        $this->assertSame(['bonus', 'product.properties.nutri-score', 'product.properties.dieet'], array_column($facets, 'label'));
        $this->assertSame([true], $facets[0]['values']['values']);
    }

    public function test_search_validates_before_any_request_and_rejects_malformed_answers(): void
    {
        $fake = new FakeAlbertHeijn;
        $search = $fake->client()->search();

        $this->assertAhError(Reason::InvalidArgument, static fn (): array => $search->suggest(''));
        $this->assertSame([], $fake->transport->requests());

        $fake->graphql(['search' => 'x'])->graphql(['searchProducts' => null]);
        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $search->suggest('a'));
        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $search->products(new SearchProductsOptions('a')));
    }

    public function test_bonus_promotions_for_the_week_the_spotlight_and_a_group(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/graphql', GoldenCases::capture('bonusPromotions.json'), GoldenCases::capture('bonusPromotions-spotlight.json'), GoldenCases::capture('bonusPromotions-group-821736.json'));
        $bonus = $fake->client()->bonus();

        $week = $bonus->promotions();
        $spotlight = $bonus->promotions(new BonusPromotionOptions(spotlight: true, promotionType: 'NATIONAL'));
        $group = $bonus->promotions(new BonusPromotionOptions(id: '821736'));

        $this->assertCount(15, $week);
        $this->assertCount(10, $spotlight);
        $this->assertCount(1, $group);
        $this->assertCount(69, $group[0]['products']);
        $bodies = array_map(static fn (Request $request): array => FakeTransport::body($request), $fake->transport->requests());
        $this->assertSame([Documents::BONUS_PROMOTIONS, Documents::BONUS_PROMOTIONS, Documents::BONUS_GROUP], array_column($bodies, 'query'));
        $this->assertStringContainsString('"variables":{"i":{}}', (string) $fake->transport->requests()[0]->body);
        $this->assertSame(['i' => ['spotlight' => true, 'promotionType' => 'NATIONAL']], $bodies[1]['variables']);
        $this->assertSame(['i' => ['id' => '821736']], $bodies[2]['variables']);
    }

    public function test_bonus_categories_send_an_empty_input_object(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/graphql', GoldenCases::capture('bonusCategories.json'));

        $categories = $fake->client()->bonus()->categories();

        $this->assertSame('groente-aardappelen', $categories[0]['id']);
        $this->assertStringContainsString('"variables":{"i":{}}', (string) $fake->transport->requests()[0]->body);
        $this->assertSame(Documents::BONUS_CATEGORIES, FakeTransport::body($fake->transport->requests()[0])['query']);
    }

    public function test_bonus_answers_must_be_well_formed(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->graphql(['bonusPromotions' => null])->graphql(['bonusCategories' => ['a' => 1]]);

        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $fake->client()->bonus()->promotions());
        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $fake->client()->bonus()->categories());
    }
}
