<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Resource;

use Generator;
use NiekNijland\AlbertHeijn\Data\Product;
use NiekNijland\AlbertHeijn\Data\ProductPage;
use NiekNijland\AlbertHeijn\Data\SearchOptions;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Graphql\Documents;
use NiekNijland\AlbertHeijn\Http\ApiClient;
use NiekNijland\AlbertHeijn\Support\Input;
use NiekNijland\AlbertHeijn\Support\Json;

final readonly class Products
{
    public function __construct(private ApiClient $api) {}

    public function search(SearchOptions $options = new SearchOptions): ProductPage
    {
        return ProductPage::fromArray(Json::object($this->api->get('/mobile-services/product/search/v2', $options->parameters())));
    }

    /**
     * Product detail through the GraphQL `product` query, including trade item data when AH has it. An unknown
     * product is reason not_found.
     */
    public function get(int $id): Product
    {
        Input::id($id, 'Product IDs');

        $data = $this->api->query(Documents::PRODUCT_DETAIL, ['productId' => $id], lookup: true);

        return Product::fromGraphql($this->product($data));
    }

    /**
     * Fetches at most 20 distinct products with one REST request, in input order. Unknown IDs are skipped silently.
     * The REST cards carry no trade item data; use tradeItem() or get() for that.
     *
     * @param  array<array-key, mixed>  $ids
     * @return list<Product>
     */
    public function many(array $ids): array
    {
        if (count($ids) > 20 || ! array_is_list($ids)) {
            throw AhException::invalidArgument('Supply a list of at most 20 product IDs.');
        }

        foreach ($ids as $id) {
            if (! is_int($id) || $id < 1) {
                throw AhException::invalidArgument('Product IDs must be positive integers.');
            }
        }

        if ($ids === []) {
            return [];
        }

        $cards = $this->api->get('/mobile-services/product/search/v2/products', ['ids' => array_values(array_unique($ids)), 'sortOn' => 'INPUT_PRODUCT_IDS']);

        return array_map(static fn (array $card): Product => Product::fromArray($card), Json::objects($cards));
    }

    /**
     * The raw GraphQL trade item (GTIN, ingredients, allergens, nutrition, storage, origin), or null when AH has none
     * (virtual bundles).
     *
     * @return array<string, mixed>|null
     */
    public function tradeItem(int $id): ?array
    {
        Input::id($id, 'Product IDs');

        $product = $this->product($this->api->query(Documents::PRODUCT_TRADE_ITEM, ['productId' => $id], lookup: true));

        return isset($product['tradeItem']) ? Json::object($product['tradeItem']) : null;
    }

    /**
     * Complementary products: {model, products}.
     *
     * @return array<string, mixed>
     */
    public function crossSells(int $id, int $limit = 10): array
    {
        Input::id($id, 'Product IDs');
        Input::range($limit, 1, 50, 'The cross-sell limit');

        $data = $this->api->query(Documents::CROSS_SELLS, ['productId' => $id, 'limit' => $limit, 'offset' => 0]);

        return Json::object($data['productCrossSellsV2'] ?? null);
    }

    /**
     * Similar products: {products}.
     *
     * @return array<string, mixed>
     */
    public function alternatives(int $id, int $size = 10): array
    {
        Input::id($id, 'Product IDs');
        Input::range($size, 1, 100, 'The alternatives size');

        $data = $this->api->query(Documents::ALTERNATIVES, ['productId' => $id, 'size' => $size]);

        return Json::object($data['productAlternatives'] ?? null);
    }

    /**
     * Other pack sizes and variants of the same product.
     *
     * @return list<array<string, mixed>>
     */
    public function otherSorts(int $id): array
    {
        Input::id($id, 'Product IDs');

        $data = $this->api->query(Documents::OTHER_SORTS, ['productId' => $id]);

        return Json::objects($data['productOtherSorts'] ?? null);
    }

    /**
     * Converts an HQ ID (hqId) to the webshop ID used everywhere else. An unknown ID is reason not_found.
     */
    public function convertId(int $sourceId): int
    {
        Input::id($sourceId, 'Product IDs');

        $data = $this->api->query(Documents::CONVERT_ID, ['sourceId' => $sourceId]);

        if (($data['productConvertId'] ?? null) === null) {
            throw new AhException(Reason::NotFound, 'AH knows no webshop product for that ID.');
        }

        return Json::integer($data['productConvertId'], 1);
    }

    /**
     * Lazy, bounded pagination. Products repeated by sponsored slots are emitted once. Stops at the last page or at
     * the first empty page; $bonusOnly filters inside the scanned pages.
     *
     * @return Generator<int, Product>
     */
    public function iterate(SearchOptions $options, int $maxPages = 5, bool $bonusOnly = false): Generator
    {
        if ($maxPages < 1 || $maxPages > 100) {
            throw AhException::invalidArgument('maxPages must be between 1 and 100.');
        }

        return $this->pages($options, $maxPages, $bonusOnly);
    }

    /**
     * @return Generator<int, Product>
     */
    private function pages(SearchOptions $options, int $maxPages, bool $bonusOnly): Generator
    {
        $seen = [];

        for ($offset = 0; $offset < $maxPages; $offset++) {
            $page = $this->search($options->withPage($options->page + $offset));

            foreach ($page->products as $product) {
                if (! isset($seen[$product->id]) && (! $bonusOnly || $product->isBonus)) {
                    $seen[$product->id] = true;

                    yield $product;
                }
            }

            if (! $page->hasNextPage() || $page->products === []) {
                break;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function product(array $data): array
    {
        if (($data['product'] ?? null) === null) {
            throw new AhException(Reason::NotFound, 'AH did not return the requested product.');
        }

        return Json::object($data['product']);
    }
}
