<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Resource;

use NiekNijland\AlbertHeijn\Data\RecipeSearchOptions;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Graphql\Documents;
use NiekNijland\AlbertHeijn\Http\Request;
use NiekNijland\AlbertHeijn\Http\Response;
use NiekNijland\AlbertHeijn\Testing\FakeAlbertHeijn;
use NiekNijland\AlbertHeijn\Testing\FakeTransport;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use NiekNijland\AlbertHeijn\Tests\GoldenCases;
use PHPUnit\Framework\TestCase;

final class RecipesTest extends TestCase
{
    use AhAssertions;

    public function test_search_returns_summaries_with_paging_and_sends_the_options(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/graphql', GoldenCases::capture('recipeSearchV2.json'));

        $result = $fake->client()->recipes()->search(new RecipeSearchOptions(query: 'pasta', filters: ['menugang' => ['voorgerecht']], sort: 'NEWEST', sortOrder: 'DESC', start: 2, size: 2));

        $this->assertSame(2399, $result['page']['total']);
        $this->assertCount(2, $result['result']);
        $body = FakeTransport::body($fake->transport->requests()[0]);
        $this->assertSame(Documents::RECIPE_SEARCH, $body['query']);
        $this->assertSame(['text' => 'pasta', 'start' => 2, 'size' => 2, 'filters' => [['group' => 'menugang', 'values' => ['voorgerecht']]], 'sortBy' => 'NEWEST', 'sortOrder' => 'DESC'], $body['variables']);
        $this->assertSame('Bearer fake-anonymous-token', $fake->transport->requests()[0]->header('Authorization'));
    }

    public function test_search_without_options_lists_all_recipes_and_rejects_a_missing_root(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->graphql(['recipeSearchV2' => ['page' => ['total' => 1, 'hasNextPage' => false], 'result' => []]])->graphql([]);

        $this->assertSame(1, $fake->client()->recipes()->search()['page']['total']);
        $this->assertSame(['start' => 0, 'size' => 10], FakeTransport::body($fake->transport->requests()[0])['variables']);
        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $fake->client()->recipes()->search());
    }

    public function test_get_returns_the_full_recipe_by_id_or_url(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/graphql', GoldenCases::capture('recipe-1303275.json'), GoldenCases::capture('recipe-1303275.json'), GoldenCases::capture('recipe-1303275.json'));
        $recipes = $fake->client()->recipes();

        $byId = $recipes->get(1303275);
        $byUrl = $recipes->get('https://www.ah.nl/allerhande/recept/R-R1303275/pasta-met-saus');
        $byPath = $recipes->get('/allerhande/recept/R-R1303275');

        $this->assertSame(1303275, $byId['id']);
        $this->assertSame($byId, $byUrl);
        $this->assertSame($byId, $byPath);
        $this->assertNotEmpty($byId['ingredients']);
        $this->assertSame(Documents::RECIPE_DETAIL, FakeTransport::body($fake->transport->requests()[0])['query']);
        $this->assertSame(['id' => 1303275], FakeTransport::body($fake->transport->requests()[1])['variables']);
        $this->assertSame(['id' => 1303275], FakeTransport::body($fake->transport->requests()[2])['variables']);
    }

    public function test_an_unknown_recipe_is_not_found(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->graphql(['recipe' => null])->respond('/graphql', ['data' => null, 'errors' => [['message' => 'Subgraph errors redacted']]]);

        $this->assertAhError(Reason::NotFound, static fn (): array => $fake->client()->recipes()->get(1));
        $this->assertAhError(Reason::NotFound, static fn (): array => $fake->client()->recipes()->get(2));
    }

    public function test_get_rejects_anything_but_an_id_or_a_recipe_url_before_any_request(): void
    {
        $fake = new FakeAlbertHeijn;
        $recipes = $fake->client()->recipes();

        foreach ([0, -1, '', '1303275', 'https://www.ah.nl/producten/6401/x', 'https://www.ah.nl/allerhande/recepten', '/allerhande/recept/x', 'not a url', 'https://evil.example/allerhande/recept/R-R1/x', 'ftp://www.ah.nl/allerhande/recept/R-R1/x', 'https://www.ah.nl/allerhande/recept/R-R0/x', 'https://www.ah.nl/allerhande/recept/R-R99999999999/x', 'https://www.ah.nl/allerhande/recept/R-R1/x/y'] as $value) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): array => $recipes->get($value));
        }

        $this->assertSame([], $fake->transport->requests());
    }

    public function test_suggest_related_and_for_product_use_their_fixtures(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/graphql', GoldenCases::capture('recipeAutoSuggestions.json'), GoldenCases::capture('recipesRelatedToRecipe.json'), GoldenCases::capture('recipeSuggestionsForProductId.json'));
        $recipes = $fake->client()->recipes();

        $suggestions = $recipes->suggest('past');
        $related = $recipes->related(1303275);
        $forProduct = $recipes->forProduct(1525);

        $this->assertSame(['Pastadeeg maken', 'bloem voor verse pasta', 'pasta', 'Pasta met courgette', 'schelpjespasta'], $suggestions);
        $this->assertCount(4, $related);
        $this->assertSame(['id' => 1201352, 'title' => 'Tagliatelle met gebakken bimi en citroen'], $related[0]);
        $this->assertCount(5, $forProduct);
        $variables = array_map(static fn (Request $request): mixed => FakeTransport::body($request)['variables'], $fake->transport->requests());
        $this->assertSame([['query' => 'past'], ['recipeId' => 1303275], ['productId' => 1525]], $variables);
    }

    public function test_suggest_related_and_for_product_validate_input_and_answers(): void
    {
        $fake = new FakeAlbertHeijn;
        $recipes = $fake->client()->recipes();

        $this->assertAhError(Reason::InvalidArgument, static fn (): array => $recipes->suggest(' '));
        $this->assertAhError(Reason::InvalidArgument, static fn (): array => $recipes->suggest(str_repeat('a', 201)));
        $this->assertAhError(Reason::InvalidArgument, static fn (): array => $recipes->related(0));
        $this->assertAhError(Reason::InvalidArgument, static fn (): array => $recipes->forProduct(0));
        $this->assertSame([], $fake->transport->requests());

        $fake->graphql(['recipeAutoSuggestions' => 'x'])->graphql(['recipeAutoSuggestions' => [1]])->graphql(['recipesRelatedToRecipe' => null]);
        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $recipes->suggest('a'));
        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $recipes->suggest('a'));
        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $recipes->related(1));
    }

    public function test_ingredient_products_scale_with_the_servings_and_leave_pantry_items_without_a_product(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/graphql', GoldenCases::capture('recipeProductSuggestionsV2.json'), GoldenCases::capture('recipeProductSuggestionsV2.json'));
        $recipes = $fake->client()->recipes();

        $suggestions = $recipes->ingredientProducts(1303275, 8);
        $recipes->ingredientProducts(1303275);

        $this->assertNotEmpty($suggestions);
        $this->assertContains(null, array_column($suggestions, 'productSuggestion'));
        $this->assertSame(Documents::RECIPE_SHOPPABLE, FakeTransport::body($fake->transport->requests()[0])['query']);
        $this->assertSame(['o' => ['recipeId' => 1303275, 'numberOfServings' => 8]], FakeTransport::body($fake->transport->requests()[0])['variables']);
        $this->assertSame(['o' => ['recipeId' => 1303275]], FakeTransport::body($fake->transport->requests()[1])['variables']);
    }

    public function test_ingredient_products_validate_input_before_any_request(): void
    {
        $fake = new FakeAlbertHeijn;

        foreach ([[0, null], [1, 0], [1, 101]] as [$id, $servings]) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): array => $fake->client()->recipes()->ingredientProducts($id, $servings));
        }

        $this->assertSame([], $fake->transport->requests());
    }

    public function test_api_errors_are_graphql_errors_and_http_400_is_graphql_too(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->respond('/graphql', ['data' => null, 'errors' => [['message' => 'Subgraph errors redacted']]]);
        $fake->transport->on('/graphql', new Response(400, '{"errors":[{"message":"Unknown argument"}]}'));

        $this->assertAhError(Reason::Graphql, static fn (): array => $fake->client()->recipes()->search());
        $this->assertAhError(Reason::Graphql, static fn (): array => $fake->client()->recipes()->search());
    }
}
