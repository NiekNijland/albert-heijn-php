<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Resource;

use NiekNijland\AlbertHeijn\Data\DeliveryAddress;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Graphql\Documents;
use NiekNijland\AlbertHeijn\Http\ApiClient;
use NiekNijland\AlbertHeijn\Support\Input;
use NiekNijland\AlbertHeijn\Support\Json;

/**
 * Read-only delivery information. This never books or reserves a delivery slot.
 */
final readonly class Delivery
{
    public function __construct(private ApiClient $api) {}

    /**
     * Completes an address from a postal code and house number and tells whether delivery is available:
     * {isComplete, isValid, isDeliveryAvailable, address}. Pass the result to DeliveryAddress::fromAddressSearch().
     *
     * @return array<string, mixed>
     */
    public function address(string $postalCode, int $houseNumber, ?string $houseNumberExtra = null): array
    {
        $address = ['postalCode' => Input::postalCode($postalCode), 'houseNumber' => Input::range($houseNumber, 1, 99_999, 'The house number')];

        if ($houseNumberExtra !== null) {
            $address['houseNumberExtra'] = Input::text($houseNumberExtra, 'The house number addition', 10);
        }

        $data = $this->api->query(Documents::ADDRESS_SEARCH, ['a' => [...$address, 'countryCode' => 'NLD']]);

        return Json::object($data['addressSearch'] ?? null);
    }

    /**
     * Delivery slot availability for the next days, one entry per day with its slots. Timestamps are UTC.
     *
     * @return list<array<string, mixed>>
     */
    public function slots(DeliveryAddress $address): array
    {
        $data = $this->api->query(Documents::DELIVERY_SLOTS, ['a' => $address]);

        return Json::objects($data['orderDeliverySlots'] ?? throw AhException::malformed());
    }
}
