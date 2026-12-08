<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Testing;

use NiekNijland\AlbertHeijn\Data\Product;

final class ProductFactory
{
    /**
     * @param  array<string, mixed>|null  $tradeItem
     */
    public static function make(
        int $id = 129400,
        string $title = 'AH Avocado eetrijp',
        ?int $priceCents = 199,
        ?int $previousPriceCents = null,
        string $unit = 'per stuk',
        ?string $imageUrl = 'https://static.ah.nl/dam/product/fake.jpg',
        ?string $brand = 'AH',
        ?string $category = 'Groente, aardappelen',
        ?string $nutriScore = null,
        bool $isBonus = false,
        ?string $bonusDescription = null,
        bool $availableOnline = true,
        bool $isOrderable = true,
        bool $isSponsored = false,
        bool $ageRestricted = false,
        string $description = '',
        ?array $tradeItem = null,
    ): Product {
        return new Product(
            id: $id,
            title: $title,
            priceCents: $priceCents,
            previousPriceCents: $previousPriceCents,
            unit: $unit,
            imageUrl: $imageUrl,
            brand: $brand,
            category: $category,
            nutriScore: $nutriScore,
            isBonus: $isBonus,
            bonusDescription: $bonusDescription,
            availableOnline: $availableOnline,
            isOrderable: $isOrderable,
            isSponsored: $isSponsored,
            ageRestricted: $ageRestricted,
            description: $description,
            tradeItem: $tradeItem,
        );
    }

    /**
     * A product card as AH returns it (prices in euros), ready for Product::fromArray().
     *
     * @return array<string, mixed>
     */
    public static function card(
        int $id = 129400,
        string $title = 'AH Avocado eetrijp',
        float $price = 1.99,
        bool $isBonus = false,
    ): array {
        return [
            'webshopId' => $id,
            'title' => $title,
            'salesUnitSize' => 'per stuk',
            'currentPrice' => $price,
            'isBonus' => $isBonus,
            'availableOnline' => true,
            'isOrderable' => true,
        ];
    }

    /**
     * A `product(id:)` GraphQL result, ready for Product::fromGraphql() or FakeAlbertHeijn::seedProduct().
     *
     * @param  array<string, mixed>|null  $tradeItem
     * @return array<string, mixed>
     */
    public static function graphql(
        int $id = 129400,
        string $title = 'AH Avocado eetrijp',
        float $price = 1.99,
        ?array $tradeItem = null,
        ?float $was = null,
        ?string $discount = null,
        ?string $nutriScore = null,
    ): array {
        return [
            'id' => $id,
            'hqId' => $id + 441_718,
            'title' => $title,
            'brand' => 'AH',
            'category' => 'Groente, aardappelen/Avocado',
            'summary' => '',
            'icons' => $nutriScore === null ? ['AVAILABLE_IN_STORE'] : ['NUTRISCORE_'.$nutriScore, 'AVAILABLE_IN_STORE'],
            'salesUnitSize' => 'per stuk',
            'webPath' => '/producten/product/wi'.$id,
            'ageCheck' => false,
            'isSponsored' => null,
            'priceV2' => [
                'now' => ['amount' => $price],
                'was' => ['amount' => $was ?? $price],
                'discount' => $discount === null ? null : ['description' => $discount],
            ],
            'availability' => ['isOrderable' => true, 'online' => ['status' => 'AVAILABLE']],
            'imagePack' => [],
            'taxonomyPath' => [['id' => 6401, 'name' => 'Groente, aardappelen', 'slugifiedName' => 'groente-aardappelen', 'active' => true]],
            'tradeItem' => $tradeItem,
        ];
    }
}
