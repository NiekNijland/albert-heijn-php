<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Data;

use JsonSerializable;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Support\Json;
use stdClass;

final readonly class Product implements JsonSerializable
{
    /**
     * @param  array<string, mixed>|null  $tradeItem
     */
    public function __construct(
        public int $id,
        public string $title,
        public ?int $priceCents,
        public ?int $previousPriceCents,
        public string $unit,
        public ?string $imageUrl,
        public ?string $brand,
        public ?string $category,
        public ?string $nutriScore,
        public bool $isBonus,
        public ?string $bonusDescription,
        public bool $availableOnline,
        public bool $isOrderable,
        public bool $isSponsored,
        public bool $ageRestricted,
        public string $description,
        public ?array $tradeItem = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $tradeItem
     */
    public static function fromArray(array $data, ?array $tradeItem = null): self
    {
        $images = Json::objects($data['images'] ?? []);
        $image = self::trustedImage(isset($images[0]['url']) ? Json::string($images[0]['url']) : null);

        return new self(
            id: Json::integer($data['webshopId'] ?? null, 1),
            title: Json::string($data['title'] ?? null),
            priceCents: Json::cents($data['currentPrice'] ?? $data['priceBeforeBonus'] ?? null),
            previousPriceCents: Json::cents($data['priceBeforeBonus'] ?? null),
            unit: Json::string($data['salesUnitSize'] ?? ''),
            imageUrl: $image,
            brand: isset($data['brand']) ? Json::string($data['brand']) : null,
            category: isset($data['mainCategory']) ? Json::string($data['mainCategory']) : null,
            nutriScore: isset($data['nutriscore']) ? Json::string($data['nutriscore']) : null,
            isBonus: Json::boolean($data['isBonus'] ?? false),
            bonusDescription: isset($data['bonusMechanism']) ? Json::string($data['bonusMechanism']) : null,
            availableOnline: Json::boolean($data['availableOnline'] ?? false),
            isOrderable: Json::boolean($data['isOrderable'] ?? false),
            isSponsored: Json::boolean($data['isSponsored'] ?? false),
            ageRestricted: Json::boolean($data['nix18'] ?? false),
            description: mb_trim(html_entity_decode(strip_tags(Json::string($data['descriptionHighlights'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
            tradeItem: $tradeItem,
        );
    }

    /**
     * Maps the `product(id:)` GraphQL result that products()->get() requests. Fields without a source are null or
     * false: nutriScore comes from the NUTRISCORE_x icon, isBonus is "a discount is present", the category is the
     * first taxonomy node, and the image is the large imagePack rendition of the first image.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromGraphql(array $data): self
    {
        $price = Json::object($data['priceV2'] ?? []);
        $now = Json::object($price['now'] ?? []);
        $was = Json::object($price['was'] ?? []);
        $discount = isset($price['discount']) ? Json::object($price['discount']) : null;
        $availability = Json::object($data['availability'] ?? []);
        $online = Json::object($availability['online'] ?? []);
        $images = $data['imagePack'] ?? [];
        $large = is_array($images) && isset($images[0]) ? Json::object(Json::object($images[0])['large'] ?? []) : [];

        return new self(
            id: Json::integer($data['id'] ?? null, 1),
            title: Json::string($data['title'] ?? null),
            priceCents: Json::cents($now['amount'] ?? null),
            previousPriceCents: Json::cents($was['amount'] ?? null),
            unit: Json::string($data['salesUnitSize'] ?? ''),
            imageUrl: self::trustedImage(isset($large['url']) ? Json::string($large['url']) : null),
            brand: isset($data['brand']) ? Json::string($data['brand']) : null,
            category: self::mainCategory($data),
            nutriScore: self::nutriScore($data['icons'] ?? []),
            isBonus: $discount !== null,
            bonusDescription: isset($discount['description']) ? Json::string($discount['description']) : null,
            availableOnline: isset($online['status']) && Json::string($online['status']) === 'AVAILABLE',
            isOrderable: Json::boolean($availability['isOrderable'] ?? false),
            isSponsored: ($data['isSponsored'] ?? null) === true,
            ageRestricted: ($data['ageCheck'] ?? null) === true,
            description: mb_trim(Json::string($data['summary'] ?? '')),
            tradeItem: isset($data['tradeItem']) ? Json::object($data['tradeItem']) : null,
        );
    }

    public function url(): string
    {
        return 'https://www.ah.nl/producten/product/wi'.$this->id;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'priceCents' => $this->priceCents,
            'previousPriceCents' => $this->previousPriceCents,
            'unit' => $this->unit,
            'imageUrl' => $this->imageUrl,
            'brand' => $this->brand,
            'category' => $this->category,
            'nutriScore' => $this->nutriScore,
            'isBonus' => $this->isBonus,
            'bonusDescription' => $this->bonusDescription,
            'availableOnline' => $this->availableOnline,
            'isOrderable' => $this->isOrderable,
            'isSponsored' => $this->isSponsored,
            'ageRestricted' => $this->ageRestricted,
            'description' => $this->description,
            'tradeItem' => $this->tradeItem === [] ? new stdClass : $this->tradeItem,
            'url' => $this->url(),
            'currency' => 'EUR',
        ];
    }

    private static function trustedImage(?string $image): ?string
    {
        if ($image === null || parse_url($image, PHP_URL_SCHEME) !== 'https' || parse_url($image, PHP_URL_HOST) !== 'static.ah.nl') {
            return null;
        }

        return $image;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function mainCategory(array $data): ?string
    {
        $path = $data['taxonomyPath'] ?? [];

        if (is_array($path) && isset($path[0])) {
            $first = Json::object($path[0]);

            if (isset($first['name'])) {
                return Json::string($first['name']);
            }
        }

        if (! isset($data['category'])) {
            return null;
        }

        return explode('/', Json::string($data['category']), 2)[0];
    }

    private static function nutriScore(mixed $icons): ?string
    {
        if (! is_array($icons)) {
            throw AhException::malformed();
        }

        foreach ($icons as $icon) {
            if (is_string($icon) && preg_match('/^NUTRISCORE_([A-E])$/D', $icon, $match) === 1) {
                return $match[1];
            }
        }

        return null;
    }
}
