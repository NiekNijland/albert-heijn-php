<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Data;

use NiekNijland\AlbertHeijn\Data\ProductPage;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Support\Json;
use NiekNijland\AlbertHeijn\Testing\ProductFactory;
use NiekNijland\AlbertHeijn\Testing\ProductPageFactory;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use NiekNijland\AlbertHeijn\Tests\GoldenCases;
use PHPUnit\Framework\TestCase;

final class ProductPageTest extends TestCase
{
    use AhAssertions;

    public function test_search_fixture_maps_pagination_products_and_taxonomy(): void
    {
        $page = ProductPage::fromArray(Json::object(Json::decode(GoldenCases::fixture('search.json'))));

        $this->assertSame(0, $page->number);
        $this->assertSame(2, $page->size);
        $this->assertSame(455, $page->totalPages);
        $this->assertSame(582865, $page->products[0]->id);
        $this->assertSame(510, $page->products[0]->priceCents);
        $this->assertTrue($page->hasNextPage());
    }

    public function test_category_fixture_exposes_filters_and_taxonomy_nodes(): void
    {
        $page = ProductPage::fromArray(Json::object(Json::decode(GoldenCases::fixture('category.json'))));

        $this->assertCount(10, $page->filters);
        $this->assertSame([], $page->categories);

        $withNodes = ProductPage::fromArray([...Json::object(Json::decode(GoldenCases::fixture('category.json'))), 'taxonomyNodes' => [['id' => 6401, 'name' => 'Groente']]]);
        $this->assertSame(6401, $withNodes->categories[0]['id']);
    }

    public function test_has_next_page_is_false_on_the_last_zero_based_page(): void
    {
        $this->assertFalse(ProductPageFactory::make(number: 2, totalPages: 3)->hasNextPage());
        $this->assertTrue(ProductPageFactory::make(number: 1, totalPages: 3)->hasNextPage());
        $this->assertFalse(ProductPageFactory::make(number: 0, totalPages: 0)->hasNextPage());
    }

    public function test_sponsored_products_beyond_the_page_size_are_preserved(): void
    {
        $cards = [ProductFactory::card(1), ProductFactory::card(2), ProductFactory::card(3)];
        $page = ProductPage::fromArray(ProductPageFactory::payload($cards, size: 2));

        $this->assertCount(3, $page->products);
    }

    public function test_json_serialisation_adds_has_next_page_last_and_keeps_empty_objects(): void
    {
        $page = new ProductPage([], 0, 30, 0, 1, [[]], [['id' => 1]]);
        $json = $page->jsonSerialize();

        $this->assertSame(['products', 'number', 'size', 'totalElements', 'totalPages', 'filters', 'categories', 'hasNextPage'], array_keys($json));
        $this->assertSame('{"products":[],"number":0,"size":30,"totalElements":0,"totalPages":1,"filters":[{}],"categories":[{"id":1}],"hasNextPage":false}', json_encode($page));
    }

    public function test_malformed_pages_are_rejected(): void
    {
        foreach ([[], ['page' => ['number' => 0, 'size' => 0, 'totalElements' => 0, 'totalPages' => 0], 'products' => []], ['page' => ['number' => 0, 'size' => 1, 'totalElements' => 0, 'totalPages' => 0]], ['page' => ['number' => 0, 'size' => 1, 'totalElements' => 0, 'totalPages' => 0], 'products' => [], 'filters' => 'x']] as $data) {
            $this->assertAhError(Reason::InvalidResponse, static fn (): ProductPage => ProductPage::fromArray($data));
        }
    }
}
