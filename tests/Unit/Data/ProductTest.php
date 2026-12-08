<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Data;

use NiekNijland\AlbertHeijn\Data\Product;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Support\Json;
use NiekNijland\AlbertHeijn\Testing\ProductFactory;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use NiekNijland\AlbertHeijn\Tests\GoldenCases;
use PHPUnit\Framework\TestCase;

final class ProductTest extends TestCase
{
    use AhAssertions;

    public function test_zero_and_missing_prices_remain_distinct_and_external_image_urls_are_removed(): void
    {
        $free = Product::fromArray(['webshopId' => 1, 'title' => 'Sample', 'currentPrice' => 0, 'priceBeforeBonus' => 2.99]);
        $unknown = Product::fromArray(['webshopId' => 2, 'title' => 'Unknown', 'images' => [['url' => 'https://untrusted.example/tracker']]]);

        $this->assertSame(0, $free->priceCents);
        $this->assertSame(299, $free->previousPriceCents);
        $this->assertNull($unknown->priceCents);
        $this->assertNull($unknown->imageUrl);
    }

    public function test_price_falls_back_to_the_price_before_bonus(): void
    {
        $product = Product::fromArray(['webshopId' => 1, 'title' => 'A', 'priceBeforeBonus' => 3.19]);

        $this->assertSame(319, $product->priceCents);
        $this->assertSame(319, $product->previousPriceCents);
    }

    public function test_only_https_images_on_the_ah_static_host_are_kept(): void
    {
        foreach (['http://static.ah.nl/a.jpg', 'https://static.ah.nl.evil.example/a.jpg', 'https://evil.example/static.ah.nl', 'ftp://static.ah.nl/a'] as $url) {
            $this->assertNull(Product::fromArray(['webshopId' => 1, 'title' => 'A', 'images' => [['url' => $url]]])->imageUrl, $url);
        }

        $kept = Product::fromArray(['webshopId' => 1, 'title' => 'A', 'images' => [['url' => 'https://static.ah.nl/a.jpg']]]);
        $this->assertSame('https://static.ah.nl/a.jpg', $kept->imageUrl);
    }

    public function test_description_strips_tags_decodes_entities_and_trims(): void
    {
        $product = Product::fromArray(['webshopId' => 1, 'title' => 'A', 'descriptionHighlights' => "  <p>Tom &amp; Jerry &quot;samen&quot;</p>\n"]);

        $this->assertSame('Tom & Jerry "samen"', $product->description);
    }

    public function test_invalid_product_shapes_fail_instead_of_coercing(): void
    {
        $this->assertAhError(Reason::InvalidResponse, static fn (): Product => Product::fromArray(['webshopId' => 'not-an-id', 'title' => 'Broken response']));
        $this->assertAhError(Reason::InvalidResponse, static fn (): Product => Product::fromArray(['webshopId' => 0, 'title' => 'A']));
        $this->assertAhError(Reason::InvalidResponse, static fn (): Product => Product::fromArray(['webshopId' => 1]));
        $this->assertAhError(Reason::InvalidResponse, static fn (): Product => Product::fromArray(['webshopId' => 1, 'title' => 'A', 'isBonus' => 'yes']));
        $this->assertAhError(Reason::InvalidResponse, static fn (): Product => Product::fromArray(['webshopId' => 1, 'title' => 'A', 'currentPrice' => -1]));
        $this->assertAhError(Reason::InvalidResponse, static fn (): Product => Product::fromArray(['webshopId' => 1, 'title' => 'A', 'images' => 'x']));
    }

    public function test_json_serialisation_uses_camel_case_in_declaration_order_with_url_and_currency(): void
    {
        $product = ProductFactory::make(id: 7, title: 'Melk', tradeItem: ['gtin' => '1']);

        $this->assertSame([
            'id', 'title', 'priceCents', 'previousPriceCents', 'unit', 'imageUrl', 'brand', 'category', 'nutriScore', 'isBonus',
            'bonusDescription', 'availableOnline', 'isOrderable', 'isSponsored', 'ageRestricted', 'description', 'tradeItem', 'url', 'currency',
        ], array_keys($product->jsonSerialize()));
        $this->assertSame('https://www.ah.nl/producten/product/wi7', $product->url());
        $this->assertSame('EUR', $product->jsonSerialize()['currency']);
    }

    public function test_an_empty_trade_item_serialises_as_an_object(): void
    {
        $this->assertStringContainsString('"tradeItem":{}', json_encode(ProductFactory::make(tradeItem: [])));
        $this->assertStringContainsString('"tradeItem":null', json_encode(ProductFactory::make()));
    }

    public function test_graphql_product_maps_the_real_avocado_response(): void
    {
        $product = Product::fromGraphql($this->fixtureProduct('product-129400.json'));

        $this->assertSame(129400, $product->id);
        $this->assertSame('AH Avocado eetrijp', $product->title);
        $this->assertSame(319, $product->priceCents);
        $this->assertSame(319, $product->previousPriceCents);
        $this->assertSame('2 stuks', $product->unit);
        $this->assertSame('AH', $product->brand);
        $this->assertSame('Groente, aardappelen', $product->category);
        $this->assertSame('A', $product->nutriScore);
        $this->assertFalse($product->isBonus);
        $this->assertNull($product->bonusDescription);
        $this->assertTrue($product->availableOnline);
        $this->assertTrue($product->isOrderable);
        $this->assertFalse($product->isSponsored);
        $this->assertFalse($product->ageRestricted);
        $this->assertStringStartsWith('Avocado is een zachte en romige vrucht.', $product->description);
        $this->assertStringContainsString("\t", $product->description);
        $this->assertStringContainsString('rendition=800x800', (string) $product->imageUrl);
        $this->assertSame('08710400388142', $product->tradeItem['gtin'] ?? null);
    }

    public function test_graphql_bonus_products_and_virtual_bundles_map_discount_and_missing_trade_items(): void
    {
        $bundle = Product::fromGraphql($this->fixtureProduct('product-582865.json'));
        $wine = Product::fromGraphql($this->fixtureProduct('product-584740.json'));
        $milk = Product::fromGraphql($this->fixtureProduct('product-1525.json'));

        $this->assertTrue($bundle->isBonus);
        $this->assertSame('5% volume voordeel', $bundle->bonusDescription);
        $this->assertSame(539, $bundle->priceCents);
        $this->assertSame(567, $bundle->previousPriceCents);
        $this->assertNull($bundle->tradeItem);
        $this->assertTrue($wine->ageRestricted);
        $this->assertNull($wine->tradeItem);
        $this->assertSame('B', $milk->nutriScore);
        $this->assertNotNull($milk->tradeItem);
    }

    public function test_the_category_comes_from_the_taxonomy_path_or_the_category_text_and_the_nutri_score_from_the_icons(): void
    {
        $fromText = Product::fromGraphql(['id' => 5, 'title' => 'A', 'category' => 'Zuivel, eieren/Melk', 'icons' => ['VEGETARIAN', 'NUTRISCORE_E']]);
        $fromPath = Product::fromGraphql(['id' => 5, 'title' => 'A', 'category' => 'x/y', 'taxonomyPath' => [['id' => 1, 'name' => 'Kaas'], ['id' => 2, 'name' => 'Plakken']], 'icons' => ['NUTRISCORE_Z']]);
        $none = Product::fromGraphql(['id' => 5, 'title' => 'A', 'taxonomyPath' => [], 'icons' => []]);

        $this->assertSame('Zuivel, eieren', $fromText->category);
        $this->assertSame('E', $fromText->nutriScore);
        $this->assertSame('Kaas', $fromPath->category);
        $this->assertNull($fromPath->nutriScore);
        $this->assertNull($none->category);
        $this->assertNull($none->nutriScore);
    }

    public function test_sponsored_and_age_check_flags_must_be_true_to_count(): void
    {
        $product = Product::fromGraphql(['id' => 5, 'title' => 'A', 'isSponsored' => true, 'ageCheck' => true]);

        $this->assertTrue($product->isSponsored);
        $this->assertTrue($product->ageRestricted);
    }

    /**
     * @return array<string, mixed>
     */
    private function fixtureProduct(string $name): array
    {
        return Json::object(Json::object(Json::object(Json::decode(GoldenCases::fixture('ah-2026-12/'.$name)))['data'])['product']);
    }

    public function test_graphql_product_tolerates_missing_optional_parts(): void
    {
        $product = Product::fromGraphql(['id' => 5, 'title' => 'Kaas', 'priceV2' => null, 'availability' => null, 'imagePack' => null, 'tradeItem' => null]);

        $this->assertNull($product->priceCents);
        $this->assertFalse($product->isBonus);
        $this->assertFalse($product->availableOnline);
        $this->assertFalse($product->isOrderable);
        $this->assertNull($product->imageUrl);
        $this->assertNull($product->tradeItem);
        $this->assertSame('', $product->unit);
    }

    public function test_only_https_static_ah_images_are_kept(): void
    {
        $kept = Product::fromGraphql(['id' => 5, 'title' => 'A', 'imagePack' => [['large' => ['url' => 'https://static.ah.nl/x.jpg']]]]);
        $dropped = Product::fromGraphql(['id' => 5, 'title' => 'A', 'imagePack' => [['large' => ['url' => 'https://evil.example/x.jpg']]]]);

        $this->assertSame('https://static.ah.nl/x.jpg', $kept->imageUrl);
        $this->assertNull($dropped->imageUrl);
    }

    public function test_graphql_product_rejects_malformed_data(): void
    {
        $this->assertAhError(Reason::InvalidResponse, static fn (): Product => Product::fromGraphql(['id' => '5', 'title' => 'A']));
        $this->assertAhError(Reason::InvalidResponse, static fn (): Product => Product::fromGraphql(['id' => 5]));
        $this->assertAhError(Reason::InvalidResponse, static fn (): Product => Product::fromGraphql(['id' => 5, 'title' => 'A', 'priceV2' => ['now' => ['amount' => 'x']]]));
        $this->assertAhError(Reason::InvalidResponse, static fn (): Product => Product::fromGraphql(['id' => 5, 'title' => 'A', 'availability' => ['isOrderable' => 'yes']]));
        $this->assertAhError(Reason::InvalidResponse, static fn (): Product => Product::fromGraphql(['id' => 5, 'title' => 'A', 'icons' => 'NUTRISCORE_A']));
    }
}
