<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Data;

use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Support\Input;

/**
 * Where to look for stores: a postal code, or a latitude and longitude. AH ranks all stores by distance, so the
 * limit is a page size, not a radius.
 */
final readonly class StoreQuery
{
    public ?string $postalCode;

    public function __construct(
        ?string $postalCode = null,
        public ?float $latitude = null,
        public ?float $longitude = null,
        public int $limit = 10,
        public int $start = 0,
    ) {
        $byLocation = $latitude !== null || $longitude !== null;

        if (($postalCode === null) === ! $byLocation) {
            throw AhException::invalidArgument('Search stores by a postal code or by a latitude and longitude, not both and not neither.');
        }

        if ($byLocation && ($latitude === null || $longitude === null || ! is_finite($latitude) || ! is_finite($longitude) || $latitude < -90.0 || $latitude > 90.0 || $longitude < -180.0 || $longitude > 180.0)) {
            throw AhException::invalidArgument('Supply a latitude between -90 and 90 and a longitude between -180 and 180.');
        }

        $this->postalCode = $postalCode === null ? null : Input::postalCode($postalCode);
        Input::range($limit, 1, 50, 'The store limit');

        if ($start < 0 || $start > Input::MAX_INT) {
            throw AhException::invalidArgument('The store start offset must be 0 or more.');
        }
    }

    /**
     * The StoresFilterInput object.
     *
     * @return array<string, mixed>
     */
    public function filter(): array
    {
        if ($this->postalCode !== null) {
            return ['postalCode' => $this->postalCode];
        }

        return ['location' => ['latitude' => $this->latitude, 'longitude' => $this->longitude]];
    }
}
