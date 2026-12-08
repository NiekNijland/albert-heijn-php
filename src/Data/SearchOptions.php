<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Data;

use NiekNijland\AlbertHeijn\Exception\AhException;

final readonly class SearchOptions
{
    public const array SORTS = ['RELEVANCE', 'PRICEHIGHLOW', 'PRICELOWHIGH', 'TAXONOMY', 'NUTRISCORE'];

    public function __construct(
        public string $query = '',
        public int $page = 0,
        public int $size = 30,
        public ?int $taxonomyId = null,
        public string $sort = 'RELEVANCE',
        public ?string $brand = null,
    ) {
        if (mb_strlen($query) > 200 || $page < 0 || $size < 1 || $size > 100 || ($taxonomyId !== null && $taxonomyId < 1)) {
            throw AhException::invalidArgument('Use a query up to 200 characters, page >= 0, size 1–100, and a positive category ID.');
        }

        if (! in_array($sort, self::SORTS, true)) {
            throw AhException::invalidArgument('Unsupported product sort order.');
        }
    }

    public function withPage(int $page): self
    {
        return new self($this->query, $page, $this->size, $this->taxonomyId, $this->sort, $this->brand);
    }

    public function withTaxonomy(int $taxonomyId): self
    {
        return new self($this->query, $this->page, $this->size, $taxonomyId, $this->sort, $this->brand);
    }

    /**
     * @return array<string, int|string>
     */
    public function parameters(): array
    {
        $parameters = ['query' => $this->query, 'page' => $this->page, 'size' => $this->size, 'sortOn' => $this->sort];

        if ($this->taxonomyId !== null) {
            $parameters['taxonomyId'] = $this->taxonomyId;
        }

        if ($this->brand !== null) {
            $parameters['brand'] = $this->brand;
        }

        return $parameters;
    }
}
