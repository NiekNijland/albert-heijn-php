<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Data;

use NiekNijland\AlbertHeijn\Data\BonusPromotionOptions;
use NiekNijland\AlbertHeijn\Data\DeliveryAddress;
use NiekNijland\AlbertHeijn\Data\RecipeSearchOptions;
use NiekNijland\AlbertHeijn\Data\SearchOptions;
use NiekNijland\AlbertHeijn\Data\SearchProductsOptions;
use NiekNijland\AlbertHeijn\Data\StoreQuery;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use PHPUnit\Framework\TestCase;
use stdClass;

final class Phase2OptionsTest extends TestCase
{
    use AhAssertions;

    public function test_recipe_search_options_build_variables_without_unset_values(): void
    {
        $this->assertSame(['start' => 0, 'size' => 10], (new RecipeSearchOptions)->variables());
        $this->assertSame(
            ['text' => 'soep', 'start' => 5, 'size' => 100, 'filters' => [['group' => 'menugang', 'values' => ['voorgerecht', 'hoofdgerecht']], ['group' => 'keuken', 'values' => ['italiaans']]], 'sortBy' => 'TOTAL_TIME', 'sortOrder' => 'ASC'],
            (new RecipeSearchOptions('soep', ['menugang' => ['voorgerecht', 'hoofdgerecht'], 'keuken' => ['italiaans']], 'TOTAL_TIME', 'ASC', 5, 100))->variables(),
        );
    }

    public function test_recipe_search_options_reject_invalid_input_in_the_constructor(): void
    {
        $invalid = [
            ['query' => ''], ['query' => '   '], ['query' => str_repeat('a', 201)],
            ['filters' => ['menugang' => []]], ['filters' => ['' => ['x']]], ['filters' => ['menugang' => [1]]], ['filters' => ['menugang' => ['']]],
            ['filters' => ['menugang' => ['a' => 'b']]], ['filters' => [str_repeat('g', 101) => ['x']]],
            ['sort' => 'RANDOM'], ['sortOrder' => 'UP'], ['start' => -1], ['start' => 2_147_483_648], ['size' => 0], ['size' => 101],
        ];

        foreach ($invalid as $arguments) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): RecipeSearchOptions => new RecipeSearchOptions(...$arguments));
        }
    }

    public function test_bonus_promotion_options_build_the_input_object(): void
    {
        $this->assertEquals(new stdClass, (new BonusPromotionOptions)->input());
        $this->assertSame(
            ['periodStart' => '2026-12-07', 'periodEnd' => '2026-12-13', 'promotionType' => 'NATIONAL', 'segmentType' => 'AH'],
            (new BonusPromotionOptions(periodStart: '2026-12-07', periodEnd: '2026-12-13', promotionType: 'NATIONAL', segmentType: 'AH'))->input(),
        );
        $this->assertSame(['id' => 'FREE5026_A'], (new BonusPromotionOptions(id: 'FREE5026_A'))->input());
        $this->assertSame(['spotlight' => true], (new BonusPromotionOptions(spotlight: true))->input());
    }

    public function test_bonus_promotion_options_reject_invalid_input(): void
    {
        $invalid = [
            ['id' => ''], ['id' => 'a b'], ['id' => str_repeat('1', 101)],
            ['periodStart' => '2026-13-01'], ['periodStart' => '07-12-2026'], ['periodEnd' => '2026-02-30'],
            ['periodStart' => '2026-12-13', 'periodEnd' => '2026-12-07'],
            ['promotionType' => 'national'], ['promotionType' => ''], ['segmentType' => 'A B'],
            ['id' => '1', 'spotlight' => true],
        ];

        foreach ($invalid as $arguments) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): BonusPromotionOptions => new BonusPromotionOptions(...$arguments));
        }
    }

    public function test_store_query_normalises_the_postal_code_and_builds_the_filter(): void
    {
        $this->assertSame(['postalCode' => '1012JS'], (new StoreQuery(postalCode: '1012 js'))->filter());
        $this->assertSame(['location' => ['latitude' => 52.0, 'longitude' => 5.0]], (new StoreQuery(latitude: 52.0, longitude: 5.0, limit: 50))->filter());
        $this->assertSame('1012JS', (new StoreQuery(postalCode: '1012JS'))->postalCode);
    }

    public function test_store_query_rejects_invalid_input(): void
    {
        $invalid = [
            [], ['postalCode' => '1012JS', 'latitude' => 52.0, 'longitude' => 5.0], ['latitude' => 52.0], ['longitude' => 5.0],
            ['postalCode' => '0123AB'], ['postalCode' => '1012'], ['postalCode' => '1012  JS'], ['postalCode' => "1012JS\n"],
            ['latitude' => 91.0, 'longitude' => 0.0], ['latitude' => 0.0, 'longitude' => -180.5], ['latitude' => NAN, 'longitude' => 0.0], ['latitude' => 0.0, 'longitude' => INF],
            ['postalCode' => '1012JS', 'limit' => 0], ['postalCode' => '1012JS', 'limit' => 51], ['postalCode' => '1012JS', 'start' => -1], ['postalCode' => '1012JS', 'start' => 2_147_483_648],
        ];

        foreach ($invalid as $arguments) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): StoreQuery => new StoreQuery(...$arguments));
        }
    }

    public function test_search_products_options_build_facets_in_a_fixed_order(): void
    {
        $this->assertSame(
            ['query' => 'kaas', 'sortType' => 'RELEVANCE', 'searchInput' => ['page' => ['number' => 0, 'size' => 20]]],
            (new SearchProductsOptions('kaas'))->input(),
        );

        $input = (new SearchProductsOptions('kaas', 2, 40, 'PRICE_LOW_HIGH', ['a-b'], true, ['a', 'e'], ['vegetarisch']))->input();

        $this->assertSame('PRICE_LOW_HIGH', $input['sortType']);
        $this->assertSame(['number' => 2, 'size' => 40], $input['searchInput']['page']);
        $this->assertSame(
            [
                ['label' => 'product.brand.name', 'values' => ['values' => ['a-b']]],
                ['label' => 'bonus', 'values' => ['values' => [true]]],
                ['label' => 'product.properties.nutri-score', 'values' => ['values' => ['a', 'e']]],
                ['label' => 'product.properties.dieet', 'values' => ['values' => ['vegetarisch']]],
            ],
            $input['searchInput']['facets'],
        );
    }

    public function test_search_products_options_reject_invalid_input(): void
    {
        $invalid = [
            ['query' => ''], ['query' => str_repeat('a', 201)], ['query' => 'a', 'page' => -1], ['query' => 'a', 'size' => 0], ['query' => 'a', 'size' => 41],
            ['query' => 'a', 'sort' => 'PRICE_HIGH_LOW'], ['query' => 'a', 'brands' => ['Old Amsterdam']], ['query' => 'a', 'brands' => [1]], ['query' => 'a', 'brands' => ['k' => 'v']],
            ['query' => 'a', 'nutriScores' => ['f']], ['query' => 'a', 'nutriScores' => ['A']], ['query' => 'a', 'diets' => ['']],
        ];

        foreach ($invalid as $arguments) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): SearchProductsOptions => new SearchProductsOptions(...$arguments));
        }
    }

    public function test_delivery_address_serialises_for_graphql_and_validates(): void
    {
        $address = new DeliveryAddress('1506 ma', 11, 'Provincialeweg', 'ZAANDAM');

        $this->assertSame(['postalCode' => '1506MA', 'houseNumber' => 11, 'city' => 'ZAANDAM', 'street' => 'Provincialeweg', 'countryCode' => 'NLD'], $address->jsonSerialize());

        $invalid = [
            ['postalCode' => 'x', 'houseNumber' => 1, 'street' => 's', 'city' => 'c'], ['postalCode' => '1506MA', 'houseNumber' => 0, 'street' => 's', 'city' => 'c'],
            ['postalCode' => '1506MA', 'houseNumber' => 1, 'street' => '', 'city' => 'c'], ['postalCode' => '1506MA', 'houseNumber' => 1, 'street' => 's', 'city' => ' '],
            ['postalCode' => '1506MA', 'houseNumber' => 1, 'street' => 's', 'city' => 'c', 'houseNumberExtra' => ''],
            ['postalCode' => '1506MA', 'houseNumber' => 1, 'street' => 's', 'city' => 'c', 'countryCode' => 'nl'],
        ];

        foreach ($invalid as $arguments) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): DeliveryAddress => new DeliveryAddress(...$arguments));
        }
    }

    public function test_delivery_address_from_an_address_search_result(): void
    {
        $result = ['isValid' => true, 'address' => ['street' => 'Provincialeweg', 'houseNumber' => 11, 'houseNumberExtra' => 'B', 'postalCode' => '1506MA', 'city' => 'ZAANDAM', 'countryCode' => 'NLD']];

        $address = DeliveryAddress::fromAddressSearch($result);

        $this->assertSame('B', $address->houseNumberExtra);
        $this->assertSame(11, DeliveryAddress::fromAddressSearch([...$result, 'address' => [...$result['address'], 'houseNumber' => '11', 'houseNumberExtra' => '', 'countryCode' => null]])->houseNumber);

        foreach ([[], ['isValid' => false, 'address' => $result['address']], ['isValid' => true, 'address' => null], ['isValid' => true, 'address' => [...$result['address'], 'city' => null]], ['isValid' => true, 'address' => [...$result['address'], 'houseNumber' => 'x']], ['isValid' => true, 'address' => [...$result['address'], 'houseNumberExtra' => 5]]] as $invalid) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): DeliveryAddress => DeliveryAddress::fromAddressSearch($invalid));
        }
    }

    public function test_search_options_can_swap_the_category(): void
    {
        $options = (new SearchOptions('kaas', 1, 5, 7, 'TAXONOMY', 'AH'))->withTaxonomy(9);

        $this->assertSame(['query' => 'kaas', 'page' => 1, 'size' => 5, 'sortOn' => 'TAXONOMY', 'taxonomyId' => 9, 'brand' => 'AH'], $options->parameters());
    }
}
