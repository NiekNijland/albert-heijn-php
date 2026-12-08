<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Resource;

use NiekNijland\AlbertHeijn\Data\SearchProductsOptions;
use NiekNijland\AlbertHeijn\Graphql\Documents;
use NiekNijland\AlbertHeijn\Http\ApiClient;
use NiekNijland\AlbertHeijn\Support\Input;
use NiekNijland\AlbertHeijn\Support\Json;

/**
 * Search extras. The plain REST product search stays products()->search().
 */
final readonly class Search
{
    public function __construct(private ApiClient $api) {}

    /**
     * Suggestion sections ("Producten", "Recepten") as {label, value, href, type, icon, suggestions[]}. The hrefs are
     * website paths and only meaningful as text.
     *
     * @return list<array<string, mixed>>
     */
    public function suggest(string $query): array
    {
        $data = $this->api->query(Documents::SEARCH_SUGGESTIONS, ['query' => Input::text($query, 'The search query')]);

        return Json::objects($data['search'] ?? null);
    }

    /**
     * Faceted product search: {totalFound, searchId, products[], facets {facets, quickFilters}}. The response lists
     * the facet labels and values that can be used for that query.
     *
     * @return array<string, mixed>
     */
    public function products(SearchProductsOptions $options): array
    {
        $data = $this->api->query(Documents::SEARCH_PRODUCTS, ['input' => $options->input()]);

        return Json::object($data['searchProducts'] ?? null);
    }
}
