<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Resource;

use NiekNijland\AlbertHeijn\Data\ProductPage;
use NiekNijland\AlbertHeijn\Data\SearchOptions;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Graphql\Documents;
use NiekNijland\AlbertHeijn\Testing\FakeAlbertHeijn;
use NiekNijland\AlbertHeijn\Testing\FakeTransport;
use NiekNijland\AlbertHeijn\Testing\ProductFactory;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use NiekNijland\AlbertHeijn\Tests\GoldenCases;
use PHPUnit\Framework\TestCase;

final class CategoriesTest extends TestCase
{
    use AhAssertions;

    public function test_top_level_lists_the_main_categories(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/graphql', GoldenCases::capture('productTopLevelTaxonomies.json'));

        $categories = $fake->client()->categories()->topLevel();

        $this->assertCount(30, $categories);
        $this->assertSame(['id' => 3024, 'name' => 'Kerst', 'slug' => 'kerst'], $categories[0]);
        $this->assertContains(6401, array_column($categories, 'id'));
        $this->assertSame(Documents::TOP_LEVEL_TAXONOMIES, FakeTransport::body($fake->transport->requests()[0])['query']);
        $this->assertSame('Bearer fake-anonymous-token', $fake->transport->requests()[0]->header('Authorization'));
    }

    public function test_tree_returns_the_flat_subtree_with_the_requested_node_first(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/graphql', GoldenCases::capture('productTaxonomyById-6401.json'));

        $nodes = $fake->client()->categories()->tree(6401);

        $this->assertCount(156, $nodes);
        $this->assertSame(6401, $nodes[0]['id']);
        $this->assertSame([0], $nodes[0]['parents']);
        $this->assertContains(5159, $nodes[0]['children']);
        $this->assertSame(['id' => 6401], FakeTransport::body($fake->transport->requests()[0])['variables']);
    }

    public function test_by_name_uses_the_slug(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/graphql', GoldenCases::capture('productTaxonomyByName-kaas.json'));

        $nodes = $fake->client()->categories()->byName('kaas');

        $this->assertSame('kaas', $nodes[0]['slug']);
        $this->assertSame(['slug' => 'kaas'], FakeTransport::body($fake->transport->requests()[0])['variables']);
    }

    public function test_an_unknown_category_is_not_found(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->graphql(['productTaxonomyById' => null])->graphql(['productTaxonomyById' => []])->graphql(['productTaxonomyByName' => []]);

        $this->assertAhError(Reason::NotFound, static fn (): array => $fake->client()->categories()->tree(1));
        $this->assertAhError(Reason::NotFound, static fn (): array => $fake->client()->categories()->tree(1));
        $this->assertAhError(Reason::NotFound, static fn (): array => $fake->client()->categories()->byName('nope'));
    }

    public function test_path_returns_the_flat_breadcrumb_for_distinct_product_ids(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/graphql', GoldenCases::capture('productTaxonomyPath.json'));

        $path = $fake->client()->categories()->path([129400, 1525, 129400]);

        $this->assertSame('groente-aardappelen', $path[0]['slugifiedName']);
        $this->assertSame(['productIds' => [129400, 1525]], FakeTransport::body($fake->transport->requests()[0])['variables']);
    }

    public function test_products_searches_the_category_with_an_empty_query(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->seedSearch([ProductFactory::card(7)]);

        $page = $fake->client()->categories()->products(2390, new SearchOptions(size: 5, taxonomyId: 1));

        $this->assertSame(7, $page->products[0]->id);
        $this->assertStringEndsWith('/mobile-services/product/search/v2?query=&page=0&size=5&sortOn=RELEVANCE&taxonomyId=2390', $fake->transport->requests()[0]->url);

        $fake->seedSearch([]);
        $fake->client()->categories()->products(6401);
        $this->assertStringEndsWith('?query=&page=0&size=30&sortOn=RELEVANCE&taxonomyId=6401', $fake->transport->requests()[1]->url);
    }

    public function test_input_is_validated_before_any_request(): void
    {
        $fake = new FakeAlbertHeijn;
        $categories = $fake->client()->categories();

        $this->assertAhError(Reason::InvalidArgument, static fn (): array => $categories->tree(0));
        foreach (['', 'Kaas', 'kaas-', '-kaas', 'a b', 'kaas/../x', str_repeat('a', 101)] as $slug) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): array => $categories->byName($slug));
        }
        foreach ([[], range(1, 21), [0], ['1'], ['a' => 1]] as $ids) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): array => $categories->path($ids));
        }
        $this->assertAhError(Reason::InvalidArgument, static fn (): ProductPage => $categories->products(0));

        $this->assertSame([], $fake->transport->requests());
    }

    public function test_malformed_answers_are_invalid_responses(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->graphql(['productTopLevelTaxonomies' => null])->graphql(['productTaxonomyPath' => 'x']);
        $fake->respond('/mobile-services/product/search/v2', ['products' => []]);

        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $fake->client()->categories()->topLevel());
        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $fake->client()->categories()->path([1]));
        $this->assertAhError(Reason::InvalidResponse, static fn (): ProductPage => $fake->client()->categories()->products(1));
    }
}
