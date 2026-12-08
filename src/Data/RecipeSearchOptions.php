<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Data;

use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Support\Input;

/**
 * Options for recipes()->search(). The query is optional (no text lists all recipes); start is an item offset, not a
 * page number. Filters map a filter group from the search response (for example "menugang") to its values.
 */
final readonly class RecipeSearchOptions
{
    public const array SORTS = ['NEWEST', 'POPULAR', 'TOTAL_TIME'];

    public const array SORT_ORDERS = ['ASC', 'DESC'];

    /** @var array<string, list<string>> */
    public array $filters;

    /**
     * @param  array<array-key, mixed>  $filters  Filter group => list of values.
     */
    public function __construct(
        public ?string $query = null,
        array $filters = [],
        public ?string $sort = null,
        public ?string $sortOrder = null,
        public int $start = 0,
        public int $size = 10,
    ) {
        if ($query !== null) {
            Input::text($query, 'The recipe query');
        }

        $checked = [];

        foreach ($filters as $group => $values) {
            if (! is_string($group) || mb_trim($group) === '' || mb_strlen($group) > 100 || ! is_array($values) || $values === [] || ! array_is_list($values)) {
                throw AhException::invalidArgument('Each recipe filter needs a group name and a non-empty list of values.');
            }

            $list = [];

            foreach ($values as $value) {
                if (! is_string($value)) {
                    throw AhException::invalidArgument('Recipe filter values must be strings.');
                }

                $list[] = Input::text($value, 'A recipe filter value', 100);
            }

            $checked[$group] = $list;
        }

        $this->filters = $checked;

        if ($sort !== null) {
            Input::oneOf($sort, self::SORTS, 'The recipe sort');
        }

        if ($sortOrder !== null) {
            Input::oneOf($sortOrder, self::SORT_ORDERS, 'The recipe sort order');
        }

        if ($start < 0 || $start > Input::MAX_INT) {
            throw AhException::invalidArgument('The recipe start offset must be 0 or more.');
        }

        Input::range($size, 1, 100, 'The recipe page size');
    }

    /**
     * GraphQL variables; unset options are left out.
     *
     * @return array<string, mixed>
     */
    public function variables(): array
    {
        $variables = [];

        if ($this->query !== null) {
            $variables['text'] = $this->query;
        }

        $variables['start'] = $this->start;
        $variables['size'] = $this->size;

        if ($this->filters !== []) {
            $variables['filters'] = array_map(
                static fn (string|int $group, array $values): array => ['group' => $group, 'values' => $values],
                array_keys($this->filters),
                array_values($this->filters),
            );
        }

        if ($this->sort !== null) {
            $variables['sortBy'] = $this->sort;
        }

        if ($this->sortOrder !== null) {
            $variables['sortOrder'] = $this->sortOrder;
        }

        return $variables;
    }
}
