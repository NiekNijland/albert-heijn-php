<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Resource;

use NiekNijland\AlbertHeijn\Data\StoreQuery;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Graphql\Documents;
use NiekNijland\AlbertHeijn\Http\ApiClient;
use NiekNijland\AlbertHeijn\Support\Input;
use NiekNijland\AlbertHeijn\Support\Json;

/**
 * Stores, opening hours and location lookups. Results are AH's own JSON.
 */
final readonly class Stores
{
    public function __construct(private ApiClient $api) {}

    /**
     * Stores ranked by distance: {pageInfo {total hasNextPage}, result[], aggregation}. `distance` is in metres and
     * `openingDays` covers two weeks.
     *
     * @return array<string, mixed>
     */
    public function search(StoreQuery $query): array
    {
        $data = $this->api->query(Documents::STORES_SEARCH, ['f' => $query->filter(), 'l' => $query->limit, 's' => $query->start]);

        return Json::object($data['storesSearch'] ?? null);
    }

    /**
     * One store. An unknown store is reason not_found.
     *
     * @return array<string, mixed>
     */
    public function get(int $id): array
    {
        $data = $this->api->query(Documents::STORES_INFORMATION, ['id' => Input::id($id, 'Store IDs')], lookup: true);

        if (($data['storesInformation'] ?? null) === null) {
            throw new AhException(Reason::NotFound, 'AH did not return the requested store.');
        }

        return Json::object($data['storesInformation']);
    }

    /**
     * Turns a place name into coordinates: {description, match, geoLocation} candidates for a StoreQuery.
     *
     * @return list<array<string, mixed>>
     */
    public function suggestLocations(string $text): array
    {
        $data = $this->api->query(Documents::STORES_LOCATION_SUGGESTIONS, ['search' => Input::text($text, 'The place name', 100)]);

        return Json::objects($data['storesGeoLocationSuggestions'] ?? null);
    }
}
