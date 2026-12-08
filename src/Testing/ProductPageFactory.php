<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Testing;

use NiekNijland\AlbertHeijn\Data\Product;
use NiekNijland\AlbertHeijn\Data\ProductPage;

final class ProductPageFactory
{
    /**
     * @param  list<Product>|null  $products
     * @param  list<array<string, mixed>>  $filters
     * @param  list<array<string, mixed>>  $categories
     */
    public static function make(?array $products = null, int $number = 0, int $size = 30, ?int $totalElements = null, int $totalPages = 1, array $filters = [], array $categories = []): ProductPage
    {
        $products ??= [ProductFactory::make()];

        return new ProductPage($products, $number, $size, $totalElements ?? count($products), $totalPages, $filters, $categories);
    }

    /**
     * A search response as AH returns it.
     *
     * @param  list<array<string, mixed>>  $cards
     * @return array<string, mixed>
     */
    public static function payload(array $cards, int $number = 0, int $size = 30, ?int $totalElements = null, int $totalPages = 1): array
    {
        return [
            'page' => ['size' => $size, 'totalElements' => $totalElements ?? count($cards), 'totalPages' => $totalPages, 'number' => $number],
            'products' => $cards,
        ];
    }
}
