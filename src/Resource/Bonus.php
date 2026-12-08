<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Resource;

use DateTimeImmutable;
use DateTimeZone;
use NiekNijland\AlbertHeijn\Data\BonusPromotionOptions;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Graphql\Documents;
use NiekNijland\AlbertHeijn\Http\ApiClient;
use NiekNijland\AlbertHeijn\Support\ClockInterface;
use NiekNijland\AlbertHeijn\Support\Json;
use stdClass;

final readonly class Bonus
{
    public function __construct(private ApiClient $api, private ClockInterface $clock) {}

    /**
     * Periods include the available section names and their promotion types.
     *
     * @return list<array<string, mixed>>
     */
    public function periods(): array
    {
        $data = $this->api->get('/mobile-services/bonuspage/v3/metadata');

        return Json::objects($data['periods'] ?? null);
    }

    /**
     * Sections contain promotion groups, not necessarily individually purchasable products. The date defaults to
     * today in Europe/Amsterdam.
     *
     * @return array<string, mixed>
     */
    public function section(string $category, ?string $date = null): array
    {
        $date ??= (new DateTimeImmutable('@'.$this->clock->now()))->setTimezone(new DateTimeZone('Europe/Amsterdam'))->format('Y-m-d');
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        if ($parsed === false || $parsed->format('Y-m-d') !== $date || mb_trim($category) === '' || mb_strlen($category) > 200) {
            throw AhException::invalidArgument('Supply a Bonus category from periods() and a valid YYYY-MM-DD date.');
        }

        return Json::object($this->api->get('/mobile-services/bonuspage/v2/section', ['application' => 'AHWEBSHOP', 'date' => $date, 'promotionType' => 'NATIONAL', 'category' => $category]));
    }

    /**
     * GraphQL promotions: the whole current week by default (all promotion types, including ETOS and Gall & Gall),
     * the spotlight items, or a single group with its products when an id is given. Filter on promotionType
     * NATIONAL for the AH bonus page.
     *
     * @return list<array<string, mixed>>
     */
    public function promotions(BonusPromotionOptions $options = new BonusPromotionOptions): array
    {
        $document = $options->id === null ? Documents::BONUS_PROMOTIONS : Documents::BONUS_GROUP;
        $data = $this->api->query($document, ['i' => $options->input()]);

        return Json::objects($data['bonusPromotions'] ?? null);
    }

    /**
     * Bonus categories as {id, title, untranslatedTitle, type, images}.
     *
     * @return list<array<string, mixed>>
     */
    public function categories(): array
    {
        $data = $this->api->query(Documents::BONUS_CATEGORIES, ['i' => new stdClass]);

        return Json::objects($data['bonusCategories'] ?? null);
    }
}
