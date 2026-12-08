<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Data;

use JsonSerializable;

final readonly class PageResult implements JsonSerializable
{
    /**
     * @param  list<array<string, mixed>>  $categories
     * @param  list<int>  $productIds
     * @param  list<array<string, mixed>>  $recipes
     * @param  list<string>  $links
     */
    public function __construct(
        public string $url,
        public string $title,
        public array $categories,
        public array $productIds,
        public array $recipes,
        public array $links,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'url' => $this->url,
            'title' => $this->title,
            'categories' => $this->categories,
            'productIds' => $this->productIds,
            'recipes' => $this->recipes,
            'links' => $this->links,
        ];
    }
}
