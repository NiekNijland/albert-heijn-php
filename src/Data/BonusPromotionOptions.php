<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Data;

use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Support\Input;
use stdClass;

/**
 * Options for bonus()->promotions(). Without options AH returns the whole current week. With an id the result is
 * that promotion group including its products.
 */
final readonly class BonusPromotionOptions
{
    public function __construct(
        public ?string $id = null,
        public ?string $periodStart = null,
        public ?string $periodEnd = null,
        public bool $spotlight = false,
        public ?string $promotionType = null,
        public ?string $segmentType = null,
    ) {
        if ($id !== null && preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $id) !== 1) {
            throw AhException::invalidArgument('A Bonus promotion ID is letters, digits, "_" or "-", up to 100 characters.');
        }

        if ($periodStart !== null) {
            Input::date($periodStart, 'periodStart');
        }

        if ($periodEnd !== null) {
            Input::date($periodEnd, 'periodEnd');
        }

        if ($periodStart !== null && $periodEnd !== null && $periodStart > $periodEnd) {
            throw AhException::invalidArgument('periodStart must not be after periodEnd.');
        }

        if ($promotionType !== null) {
            Input::token($promotionType, 'promotionType');
        }

        if ($segmentType !== null) {
            Input::token($segmentType, 'segmentType');
        }

        if ($id !== null && $spotlight) {
            throw AhException::invalidArgument('A promotion ID cannot be combined with spotlight.');
        }
    }

    /**
     * The PromotionSearchInput object; an empty input is an empty JSON object.
     *
     * @return array<string, mixed>|stdClass
     */
    public function input(): array|stdClass
    {
        $input = [];

        foreach (['id' => $this->id, 'periodStart' => $this->periodStart, 'periodEnd' => $this->periodEnd] as $key => $value) {
            if ($value !== null) {
                $input[$key] = $value;
            }
        }

        if ($this->spotlight) {
            $input['spotlight'] = true;
        }

        if ($this->promotionType !== null) {
            $input['promotionType'] = $this->promotionType;
        }

        if ($this->segmentType !== null) {
            $input['segmentType'] = $this->segmentType;
        }

        return $input === [] ? new stdClass : $input;
    }
}
