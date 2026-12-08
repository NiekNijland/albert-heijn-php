<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Data;

use JsonSerializable;
use NiekNijland\AlbertHeijn\Support\Json;
use stdClass;

final readonly class ProductPage implements JsonSerializable
{
    /**
     * @param  list<Product>  $products
     * @param  list<array<string, mixed>>  $filters
     * @param  list<array<string, mixed>>  $categories
     */
    public function __construct(
        public array $products,
        public int $number,
        public int $size,
        public int $totalElements,
        public int $totalPages,
        public array $filters,
        public array $categories,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $page = Json::object($data['page'] ?? null);

        return new self(
            array_map(static fn (array $product): Product => Product::fromArray($product), Json::objects($data['products'] ?? null)),
            Json::integer($page['number'] ?? null),
            Json::integer($page['size'] ?? null, 1),
            Json::integer($page['totalElements'] ?? null),
            Json::integer($page['totalPages'] ?? null),
            Json::objects($data['filters'] ?? []),
            Json::objects($data['taxonomyNodes'] ?? []),
        );
    }

    public function hasNextPage(): bool
    {
        return $this->number + 1 < $this->totalPages;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'products' => $this->products,
            'number' => $this->number,
            'size' => $this->size,
            'totalElements' => $this->totalElements,
            'totalPages' => $this->totalPages,
            'filters' => array_map($this->object(...), $this->filters),
            'categories' => array_map($this->object(...), $this->categories),
            'hasNextPage' => $this->hasNextPage(),
        ];
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>|stdClass
     */
    private function object(array $node): array|stdClass
    {
        return $node === [] ? new stdClass : $node;
    }
}
