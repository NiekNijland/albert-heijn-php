<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Integration;

use NiekNijland\AlbertHeijn\AlbertHeijn;
use NiekNijland\AlbertHeijn\Config;
use NiekNijland\AlbertHeijn\Data\BonusPromotionOptions;
use NiekNijland\AlbertHeijn\Data\DeliveryAddress;
use NiekNijland\AlbertHeijn\Data\RecipeSearchOptions;
use NiekNijland\AlbertHeijn\Data\SearchOptions;
use NiekNijland\AlbertHeijn\Data\SearchProductsOptions;
use NiekNijland\AlbertHeijn\Data\StoreQuery;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Http\ApiTransport;
use NiekNijland\AlbertHeijn\Http\GuzzleTransport;
use NiekNijland\AlbertHeijn\Support\Json;
use NiekNijland\AlbertHeijn\Support\SystemClock;
use NiekNijland\AlbertHeijn\Testing\FakeAlbertHeijn;
use NiekNijland\AlbertHeijn\Testing\ProductFactory;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Opt-in live checks (AH_LIVE_TESTS=1). They only read public data; GraphQL mutations are validated with their
 * root field skipped, so nothing is ever executed or changed.
 */
final class LiveAhTest extends TestCase
{
    protected function setUp(): void
    {
        if (getenv('AH_LIVE_TESTS') !== '1') {
            $this->markTestSkipped('Opt in with AH_LIVE_TESTS=1. Live tests only read public AH data.');
        }
    }

    public function test_live_catalogue_product_and_bonus(): void
    {
        $ah = new AlbertHeijn;

        $page = $ah->products()->search(new SearchOptions(query: 'melk', size: 3));
        $this->assertGreaterThan(0, $page->totalElements);
        $this->assertNotEmpty($page->products);

        $product = $ah->products()->get(129400);
        $this->assertSame(129400, $product->id);
        $this->assertStringContainsString('Avocado', $product->title);

        $this->assertNotEmpty($ah->bonus()->periods());
        $this->assertGreaterThan(0, $ah->products()->search(new SearchOptions(size: 3, taxonomyId: 6401))->totalElements);
    }

    public function test_an_unknown_product_is_not_found(): void
    {
        try {
            (new AlbertHeijn)->products()->get(2_000_000_000);
            $this->fail('Expected not_found.');
        } catch (AhException $exception) {
            $this->assertSame(Reason::NotFound, $exception->reason);
        }
    }

    public function test_live_products_recipes_categories_bonus_stores_delivery_and_search(): void
    {
        $ah = new AlbertHeijn;

        $this->assertSame(129400, $ah->products()->convertId(571118));
        $this->assertCount(2, $ah->products()->many([129400, 1525]));
        $this->assertArrayHasKey('gtin', $ah->products()->tradeItem(129400) ?? []);
        $this->assertNotEmpty($ah->products()->crossSells(129400, 3)['products']);
        $this->assertNotEmpty($ah->products()->alternatives(1525, 3)['products']);
        $this->assertNotEmpty($ah->products()->otherSorts(1525));

        $recipes = $ah->recipes()->search(new RecipeSearchOptions(query: 'pasta', size: 2));
        $this->assertNotEmpty($recipes['result']);
        $id = Json::integer($recipes['result'][0]['id'], 1);
        $this->assertSame($id, $ah->recipes()->get($id)['id']);
        $this->assertNotEmpty($ah->recipes()->suggest('past'));
        $this->assertNotEmpty($ah->recipes()->forProduct(1525));
        $ah->recipes()->related($id);
        $this->assertNotEmpty($ah->recipes()->ingredientProducts($id, 2));

        $top = $ah->categories()->topLevel();
        $this->assertNotEmpty($top);
        $this->assertSame(6401, $ah->categories()->tree(6401)[0]['id']);
        $this->assertNotEmpty($ah->categories()->byName('kaas'));
        $this->assertNotEmpty($ah->categories()->path([129400]));
        $this->assertGreaterThan(0, $ah->categories()->products(6401, new SearchOptions(size: 3))->totalElements);

        $this->assertNotEmpty($ah->bonus()->promotions(new BonusPromotionOptions(spotlight: true)));
        $this->assertNotEmpty($ah->bonus()->categories());

        $stores = $ah->stores()->search(new StoreQuery(postalCode: '1012JS', limit: 1));
        $this->assertNotEmpty($stores['result']);
        $this->assertNotEmpty($ah->stores()->get(Json::integer($stores['result'][0]['id'], 1)));
        $this->assertNotEmpty($ah->stores()->suggestLocations('Utrecht'));

        $address = $ah->delivery()->address('1506MA', 11);
        $this->assertNotEmpty($ah->delivery()->slots(DeliveryAddress::fromAddressSearch($address)));

        $this->assertNotEmpty($ah->search()->suggest('melk'));
        $this->assertGreaterThan(0, $ah->search()->products(new SearchProductsOptions('kaas', size: 3))['totalFound']);
    }

    public function test_website_scraping_is_best_effort(): void
    {
        $ah = new AlbertHeijn;

        try {
            $page = $ah->website()->page('/producten/6401/groente-aardappelen');
            $this->assertNotEmpty($page->productIds);
        } catch (AhException $exception) {
            $this->assertContains($exception->reason, [Reason::AccessDenied, Reason::RateLimited, Reason::Transport], 'the website may block automated clients');
        }
    }

    public function test_actual_sdk_graphql_documents_validate_with_execution_explicitly_skipped(): void
    {
        $documents = $this->captureSdkDocuments();
        $this->assertCount(38, $documents);

        $config = new Config;
        $transport = new ApiTransport(new GuzzleTransport, new SystemClock, $config);
        $token = (new AlbertHeijn)->auth()->token('anonymous');

        foreach ($documents as [$query, $variables]) {
            $skipped = preg_replace('/^((?:mutation|query)[^{]+\{\s*\w+(?:\([^)]*\))?)/', '$1 @skip(if: true)', $query, 1, $replacements);
            $this->assertSame(1, $replacements, 'Every document must skip its root field before it is sent to AH.');

            $response = $transport->send('POST', '/graphql', ['query' => $skipped, 'variables' => $variables === [] ? new stdClass : $variables], $token->accessToken, true);

            $this->assertArrayNotHasKey('errors', $response, (string) json_encode($response));
            $this->assertEmpty((array) $response['data']);
        }
    }

    /**
     * @return list<array{string, array<string, mixed>}>
     */
    private function captureSdkDocuments(): array
    {
        $fake = (new FakeAlbertHeijn)->connect('contract-validation', 'fake-never-send');
        foreach ([
            ['basketItemsAdd' => ['status' => 'SUCCESS', 'result' => []]],
            ['basketItemsUpdate' => ['status' => 'SUCCESS', 'result' => []]],
            ['basketItemsDelete' => ['status' => 'SUCCESS', 'result' => []]],
            ['favoriteListAddV2' => ['status' => 'SUCCESS', 'result' => []]],
            ['favoriteListProductsAddV2' => ['status' => 'SUCCESS']],
            ['favoriteListProductsDeleteV2' => ['status' => 'SUCCESS']],
            ['basket' => []],
            ['favoriteListV2' => [['id' => 'UNUSED']]],
            ['favoriteListV2' => []],
            ['member' => []],
            ['posReceiptsPage' => ['posReceipts' => []]],
            ['posReceiptDetails' => []],
        ] as $data) {
            $fake->graphql($data);
        }
        $ah = $fake->client('contract-validation');
        $ah->basket()->add(129400);
        $ah->basket()->setQuantity(129400, 2);
        $ah->basket()->remove(129400);
        $ah->favorites()->create('Contract validation');
        $ah->favorites()->addProduct('UNUSED', 129400);
        $ah->favorites()->removeItems('UNUSED', ['UNUSED']);
        $ah->basket()->get();
        $ah->favorites()->get('UNUSED');
        $ah->favorites()->all();
        $ah->account()->profile();
        $ah->account()->receipts();
        $ah->account()->receipt('UNUSED');

        $fake->graphql(['product' => ProductFactory::graphql()]);
        $fake->graphql(['product' => ['tradeItem' => null]]);
        foreach ([
            ['productCrossSellsV2' => []], ['productAlternatives' => []], ['productOtherSorts' => []], ['productConvertId' => 1],
            ['recipeSearchV2' => []], ['recipe' => ['id' => 1]], ['recipeAutoSuggestions' => []], ['recipesRelatedToRecipe' => []],
            ['recipeSuggestionsForProductId' => []], ['recipeProductSuggestionsV2' => []],
            ['productTopLevelTaxonomies' => []], ['productTaxonomyById' => [['id' => 1]]], ['productTaxonomyByName' => [['id' => 1]]], ['productTaxonomyPath' => []],
            ['bonusPromotions' => []], ['bonusPromotions' => []], ['bonusCategories' => []],
            ['storesSearch' => []], ['storesInformation' => ['id' => 1]], ['storesGeoLocationSuggestions' => []],
            ['addressSearch' => []], ['orderDeliverySlots' => []],
            ['search' => []], ['searchProducts' => []],
        ] as $data) {
            $fake->graphql($data);
        }
        $ah->products()->get(129400);
        $ah->products()->tradeItem(129400);
        $ah->products()->crossSells(129400);
        $ah->products()->alternatives(1525);
        $ah->products()->otherSorts(1525);
        $ah->products()->convertId(571118);
        $ah->recipes()->search(new RecipeSearchOptions(query: 'pasta', filters: ['menugang' => ['voorgerecht']], sort: 'NEWEST', sortOrder: 'DESC', start: 1, size: 2));
        $ah->recipes()->get(1303275);
        $ah->recipes()->suggest('past');
        $ah->recipes()->related(1303275);
        $ah->recipes()->forProduct(1525);
        $ah->recipes()->ingredientProducts(1303275, 4);
        $ah->categories()->topLevel();
        $ah->categories()->tree(6401);
        $ah->categories()->byName('kaas');
        $ah->categories()->path([129400]);
        $ah->bonus()->promotions(new BonusPromotionOptions(periodStart: '2026-12-07', periodEnd: '2026-12-13', promotionType: 'NATIONAL'));
        $ah->bonus()->promotions(new BonusPromotionOptions(id: '821736'));
        $ah->bonus()->categories();
        $ah->stores()->search(new StoreQuery(postalCode: '1012JS', limit: 2, start: 1));
        $ah->stores()->get(5606);
        $ah->stores()->suggestLocations('Utrecht');
        $ah->delivery()->address('1506MA', 11);
        $ah->delivery()->slots(new DeliveryAddress('1506MA', 11, 'Provincialeweg', 'ZAANDAM'));
        $ah->search()->suggest('melk');
        $ah->search()->products(new SearchProductsOptions('kaas', brands: ['old-amsterdam'], bonusOnly: true, nutriScores: ['a'], diets: ['vegetarisch']));

        $documents = [];
        foreach ($fake->transport->requests() as $request) {
            $body = Json::object(Json::decode((string) $request->body));
            $variables = $body['variables'] ?? [];
            $documents[] = [(string) $body['query'], is_array($variables) ? $variables : []];
        }

        return $documents;
    }
}
