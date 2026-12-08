<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Resource;

use NiekNijland\AlbertHeijn\Data\ProductPage;
use NiekNijland\AlbertHeijn\Data\SearchOptions;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Graphql\Documents;
use NiekNijland\AlbertHeijn\Http\ApiClient;
use NiekNijland\AlbertHeijn\Support\Input;
use NiekNijland\AlbertHeijn\Support\Json;

/**
 * The product taxonomy (categories) through the GraphQL API.
 */
final readonly class Categories
{
    public function __construct(private ApiClient $api) {}

    /**
     * The top-level categories as {id, name, slug}.
     *
     * @return list<array<string, mixed>>
     */
    public function topLevel(): array
    {
        $data = $this->api->query(Documents::TOP_LEVEL_TAXONOMIES);

        return Json::objects($data['productTopLevelTaxonomies'] ?? null);
    }

    /**
     * A category and all its descendants as AH's flat list: the requested node first, then every descendant at any
     * depth. `parents` and `children` hold category IDs; some children may be absent from the list. An unknown ID
     * is reason not_found.
     *
     * @return list<array<string, mixed>>
     */
    public function tree(int $id): array
    {
        $data = $this->api->query(Documents::TAXONOMY_BY_ID, ['id' => Input::id($id, 'Category IDs')]);

        return $this->nodes($data['productTaxonomyById'] ?? null);
    }

    /**
     * Same as tree(), looked up by the category slug (for example "kaas").
     *
     * @return list<array<string, mixed>>
     */
    public function byName(string $slug): array
    {
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) !== 1 || strlen($slug) > 100) {
            throw AhException::invalidArgument('A category slug is lower-case letters and digits separated by "-".');
        }

        $data = $this->api->query(Documents::TAXONOMY_BY_NAME, ['slug' => $slug]);

        return $this->nodes($data['productTaxonomyByName'] ?? null);
    }

    /**
     * The breadcrumb of up to 20 products as one flat list of {id, name, slugifiedName, active}, the products'
     * paths concatenated in input order (AH does not mark where one path ends; query one product to get one path).
     *
     * @param  array<array-key, mixed>  $productIds
     * @return list<array<string, mixed>>
     */
    public function path(array $productIds): array
    {
        $data = $this->api->query(Documents::TAXONOMY_PATH, ['productIds' => Input::ids($productIds, 'product IDs', 20)]);

        return Json::objects($data['productTaxonomyPath'] ?? null);
    }

    /**
     * Products in a category (REST search with the category as filter; the query may be empty).
     */
    public function products(int $id, SearchOptions $options = new SearchOptions): ProductPage
    {
        return ProductPage::fromArray(Json::object($this->api->get('/mobile-services/product/search/v2', $options->withTaxonomy(Input::id($id, 'Category IDs'))->parameters())));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function nodes(mixed $value): array
    {
        if ($value === null || $value === []) {
            throw new AhException(Reason::NotFound, 'AH did not return the requested category.');
        }

        return Json::objects($value);
    }
}
