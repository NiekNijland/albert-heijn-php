<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Resource;

use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Http\ApiClient;
use NiekNijland\AlbertHeijn\Support\Json;

final readonly class FavoriteLists
{
    private const string FIELDS = 'id description totalSize items { id productId quantity }';

    public function __construct(private ApiClient $api) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $data = $this->api->query('query SdkFavoriteLists($ids: [String!]!) { favoriteListV2(ids: $ids) { '.self::FIELDS.' } }', ['ids' => []], true);

        return Json::objects($data['favoriteListV2'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $id): array
    {
        $data = $this->api->query('query SdkFavoriteList($ids: [String!]!) { favoriteListV2(ids: $ids) { '.self::FIELDS.' } }', ['ids' => [$this->id($id)]], true);
        $lists = Json::objects($data['favoriteListV2'] ?? null);

        if ($lists === []) {
            throw new AhException(Reason::NotFound, 'AH did not return the requested favorite list.');
        }

        return $lists[0];
    }

    /**
     * @return array<string, mixed>
     */
    public function create(string $name): array
    {
        if (mb_trim($name) === '' || mb_strlen($name) > 100) {
            throw AhException::invalidArgument('A list name must contain 1–100 characters.');
        }

        $data = $this->api->mutation('mutation SdkFavoriteCreate($name: String!) { favoriteListAddV2(description: $name) { status errorMessage result { '.self::FIELDS.' } } }', ['name' => $name]);
        $result = $this->confirmed($data, 'favoriteListAddV2');

        return Json::object($result['result'] ?? null, outcomeUnknown: true);
    }

    public function addProduct(string $id, int $productId, int $quantity = 1): void
    {
        if ($productId < 1 || $quantity < 1 || $quantity > 99) {
            throw AhException::invalidArgument('Use a positive product ID and quantity 1–99.');
        }

        $data = $this->api->mutation('mutation SdkFavoriteAdd($id: String!, $products: [FavoriteListProductMutation!]!) { favoriteListProductsAddV2(id: $id, products: $products) { status errorMessage } }', ['id' => $this->id($id), 'products' => [['productId' => $productId, 'quantity' => $quantity]]]);
        $this->confirmed($data, 'favoriteListProductsAddV2');
    }

    /**
     * Uses the list item IDs returned by get(), not product IDs.
     *
     * @param  array<array-key, mixed>  $itemIds
     */
    public function removeItems(string $id, array $itemIds): void
    {
        if ($itemIds === [] || ! array_is_list($itemIds) || count($itemIds) > 50) {
            throw AhException::invalidArgument('Supply 1–50 list item IDs.');
        }

        $listId = $this->id($id);
        $items = [];

        foreach ($itemIds as $itemId) {
            $items[] = $this->id(is_string($itemId) ? $itemId : '');
        }

        $data = $this->api->mutation('mutation SdkFavoriteRemove($id: String!, $items: [String!]!) { favoriteListProductsDeleteV2(id: $id, itemIds: $items) { status errorMessage } }', ['id' => $listId, 'items' => $items]);
        $this->confirmed($data, 'favoriteListProductsDeleteV2');
    }

    private function id(string $id): string
    {
        if (preg_match('/^[a-zA-Z0-9-]{1,100}$/D', $id) !== 1) {
            throw AhException::invalidArgument('Invalid favorite list or item ID.');
        }

        return mb_strtoupper($id);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function confirmed(array $data, string $operation): array
    {
        $result = Json::object($data[$operation] ?? null, outcomeUnknown: true);

        if (($result['status'] ?? null) !== 'SUCCESS') {
            throw new AhException(Reason::MutationRejected, 'AH did not confirm the favorite-list change. Read the list before retrying.', outcomeUnknown: true);
        }

        return $result;
    }
}
