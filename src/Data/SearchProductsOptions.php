<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Data;

use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Support\Input;

/**
 * Options for search()->products(), the faceted product search. Facets of different kinds combine with AND; $bonusOnly keeps bonus products only. Brands
 * are facet slugs as listed in the response ("old-amsterdam"), nutri scores are letters a to e, diets are the
 * values AH lists under "product.properties.dieet".
 */
final readonly class SearchProductsOptions
{
    public const array SORTS = ['RELEVANCE', 'PRICE_LOW_HIGH'];

    /**
     * @param  list<string>  $brands
     * @param  list<string>  $nutriScores
     * @param  list<string>  $diets
     */
    public function __construct(
        public string $query,
        public int $page = 0,
        public int $size = 20,
        public string $sort = 'RELEVANCE',
        public array $brands = [],
        public bool $bonusOnly = false,
        public array $nutriScores = [],
        public array $diets = [],
    ) {
        Input::text($query, 'The search query');

        if ($page < 0 || $page > Input::MAX_INT) {
            throw AhException::invalidArgument('The search page must be 0 or more.');
        }

        Input::range($size, 1, 40, 'The search page size');
        Input::oneOf($sort, self::SORTS, 'The search sort');

        foreach ([$brands, $diets] as $values) {
            $this->slugs($values);
        }

        $this->slugs($nutriScores, '/^[a-e]$/D');
    }

    /**
     * The SearchProductsInput object.
     *
     * @return array<string, mixed>
     */
    public function input(): array
    {
        $facets = [];

        foreach ([
            'product.brand.name' => $this->brands,
            'bonus' => $this->bonusOnly ? [true] : [],
            'product.properties.nutri-score' => $this->nutriScores,
            'product.properties.dieet' => $this->diets,
        ] as $label => $values) {
            if ($values !== []) {
                $facets[] = ['label' => $label, 'values' => ['values' => $values]];
            }
        }

        $searchInput = ['page' => ['number' => $this->page, 'size' => $this->size]];

        if ($facets !== []) {
            $searchInput['facets'] = $facets;
        }

        return ['query' => $this->query, 'sortType' => $this->sort, 'searchInput' => $searchInput];
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    private function slugs(array $values, string $pattern = '/^[a-z0-9][a-z0-9._-]{0,99}$/D'): void
    {
        if (! array_is_list($values)) {
            throw AhException::invalidArgument('Facet values must be a list.');
        }

        foreach ($values as $value) {
            if (! is_string($value) || preg_match($pattern, $value) !== 1) {
                throw AhException::invalidArgument('Facet values must be lower-case slugs (nutri scores: a to e).');
            }
        }
    }
}
