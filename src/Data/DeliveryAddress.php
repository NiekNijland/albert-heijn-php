<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Data;

use JsonSerializable;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Support\Input;

/**
 * A delivery address for delivery()->slots(). Build it from the completed address that delivery()->address()
 * returns (fromAddressSearch()) or supply every part yourself. It is personal data: the SDK never logs it.
 */
final readonly class DeliveryAddress implements JsonSerializable
{
    public string $postalCode;

    public function __construct(
        string $postalCode,
        public int $houseNumber,
        public string $street,
        public string $city,
        public ?string $houseNumberExtra = null,
        public string $countryCode = 'NLD',
    ) {
        $this->postalCode = Input::postalCode($postalCode);
        Input::range($houseNumber, 1, 99_999, 'The house number');
        Input::text($street, 'The street', 100);
        Input::text($city, 'The city', 100);

        if ($houseNumberExtra !== null) {
            Input::text($houseNumberExtra, 'The house number addition', 10);
        }

        if (preg_match('/^[A-Z]{3}$/D', $countryCode) !== 1) {
            throw AhException::invalidArgument('The country code must be three upper-case letters such as NLD.');
        }
    }

    /**
     * @param  array<array-key, mixed>  $result  The value returned by delivery()->address().
     */
    public static function fromAddressSearch(array $result): self
    {
        $address = $result['address'] ?? null;

        if (($result['isValid'] ?? null) !== true || ! is_array($address)) {
            throw AhException::invalidArgument('The address search result does not contain a valid address.');
        }

        $houseNumber = $address['houseNumber'] ?? null;
        $extra = $address['houseNumberExtra'] ?? null;

        if (! is_string($address['postalCode'] ?? null) || ! is_string($address['street'] ?? null) || ! is_string($address['city'] ?? null) || (! is_int($houseNumber) && (! is_string($houseNumber) || ! ctype_digit($houseNumber))) || ($extra !== null && ! is_string($extra))) {
            throw AhException::invalidArgument('The address search result is incomplete.');
        }

        return new self(
            postalCode: $address['postalCode'],
            houseNumber: (int) $houseNumber,
            street: $address['street'],
            city: $address['city'],
            houseNumberExtra: $extra === '' ? null : $extra,
            countryCode: is_string($address['countryCode'] ?? null) ? $address['countryCode'] : 'NLD',
        );
    }

    /**
     * The MemberAddressInput object.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $address = ['postalCode' => $this->postalCode, 'houseNumber' => $this->houseNumber];

        if ($this->houseNumberExtra !== null) {
            $address['houseNumberExtra'] = $this->houseNumberExtra;
        }

        return [...$address, 'city' => $this->city, 'street' => $this->street, 'countryCode' => $this->countryCode];
    }
}
