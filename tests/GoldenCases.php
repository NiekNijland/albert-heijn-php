<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests;

use NiekNijland\AlbertHeijn\Data\RecipeSearchOptions;
use NiekNijland\AlbertHeijn\Data\SearchOptions;
use NiekNijland\AlbertHeijn\Data\StoreQuery;
use NiekNijland\AlbertHeijn\Http\Response;
use NiekNijland\AlbertHeijn\Support\CanonicalJson;
use NiekNijland\AlbertHeijn\Testing\FakeAlbertHeijn;
use RuntimeException;

/**
 * Produces the golden files from the fixtures through the real client. golden/ must stay byte-identical across the
 * PHP, Go and Rust ports.
 */
final class GoldenCases
{
    public static function fixture(string $name): string
    {
        $contents = file_get_contents(__DIR__.'/Fixtures/'.$name);

        if ($contents === false) {
            throw new RuntimeException('Missing fixture '.$name);
        }

        return $contents;
    }

    /**
     * A 200 response carrying a real capture from tests/Fixtures/ah-2026-12.
     */
    public static function capture(string $name): Response
    {
        return new Response(200, self::fixture('ah-2026-12/'.$name));
    }

    /**
     * @return array<string, string> golden file name => canonical JSON
     */
    public static function all(): array
    {
        return [
            'product-page.json' => self::productPage('search.json', new SearchOptions(query: 'melk', size: 2)),
            'product-category-page.json' => self::productPage('category.json', new SearchOptions(size: 2, taxonomyId: 6401)),
            'product-detail.json' => self::productDetail(),
            'bonus-periods.json' => self::bonusPeriods(),
            'recipe.json' => self::recipe(),
            'page-result.json' => self::pageResult(),
            'recipe-search.json' => self::graphql('recipeSearchV2.json', static fn (FakeAlbertHeijn $fake): mixed => $fake->client()->recipes()->search(new RecipeSearchOptions(query: 'pasta', size: 2))),
            'recipe-detail.json' => self::graphql('recipe-1303275.json', static fn (FakeAlbertHeijn $fake): mixed => $fake->client()->recipes()->get(1303275)),
            'taxonomy-tree-6401.json' => self::graphql('productTaxonomyById-6401.json', static fn (FakeAlbertHeijn $fake): mixed => $fake->client()->categories()->tree(6401)),
            'store-search.json' => self::graphql('storesSearch-postalcode.json', static fn (FakeAlbertHeijn $fake): mixed => $fake->client()->stores()->search(new StoreQuery(postalCode: '1012JS', limit: 3))),
            'bonus-promotions.json' => self::graphql('bonusPromotions.json', static fn (FakeAlbertHeijn $fake): mixed => $fake->client()->bonus()->promotions()),
            'search-suggestions.json' => self::graphql('search-suggestions.json', static fn (FakeAlbertHeijn $fake): mixed => $fake->client()->search()->suggest('melk')),
        ];
    }

    private static function productPage(string $fixture, SearchOptions $options): string
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/mobile-services/product/search/v2', new Response(200, self::fixture($fixture)));

        return CanonicalJson::encode($fake->client()->products()->search($options));
    }

    private static function productDetail(): string
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/graphql', new Response(200, self::fixture('ah-2026-12/product-129400.json')));

        return CanonicalJson::encode($fake->client()->products()->get(129400));
    }

    private static function bonusPeriods(): string
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/mobile-services/bonuspage/v3/metadata', new Response(200, self::fixture('bonus.json')));

        return CanonicalJson::encode($fake->client()->bonus()->periods());
    }

    private static function recipe(): string
    {
        $fake = new FakeAlbertHeijn;
        $fake->seedPage('<html><title>AH Recept</title><script type="application/ld+json">'.self::fixture('recipe.json').'</script></html>');

        return CanonicalJson::encode($fake->client()->website()->page('/allerhande/recept/R-R1197537/plaattaart-met-prei-spruitjes-en-spek')->recipes[0]);
    }

    /**
     * @param  callable(FakeAlbertHeijn): mixed  $call
     */
    private static function graphql(string $fixture, callable $call): string
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/graphql', self::capture($fixture));

        return CanonicalJson::encode($call($fake));
    }

    private static function pageResult(): string
    {
        $fake = new FakeAlbertHeijn;
        $fake->seedPage(self::fixture('category.html'));

        return CanonicalJson::encode($fake->client()->website()->page('/producten/6401/groente-aardappelen'));
    }
}
