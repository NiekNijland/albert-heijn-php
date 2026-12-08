<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Resource;

use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Http\ApiClient;
use NiekNijland\AlbertHeijn\Support\Json;
use NiekNijland\AlbertHeijn\Support\KeyedLock;

final readonly class Basket
{
    private const string FIELDS = 'summary { orderId state quantity price { totalPrice { amount } discount { amount } } } itemsInList { id quantity } itemsInOrder { id quantity isClosed }';

    public function __construct(
        private ApiClient $api,
        private KeyedLock $lock,
        private string $profile = 'anonymous',
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function get(): array
    {
        $data = $this->api->query('query SdkBasket { basket { '.self::FIELDS.' } }', member: true);

        return Json::object($data['basket'] ?? null);
    }

    /**
     * Increments the basket quantity. This operation is never automatically retried.
     *
     * @return array<string, mixed>
     */
    public function add(int $productId, int $quantity = 1): array
    {
        $this->validate($productId, $quantity, 1);

        return $this->change('basketItemsAdd', 'BasketMutation', [['id' => $productId, 'quantity' => $quantity, 'description' => null]]);
    }

    /**
     * Sets the absolute quantity; zero removes the item.
     *
     * @return array<string, mixed>
     */
    public function setQuantity(int $productId, int $quantity): array
    {
        $this->validate($productId, $quantity, 0);

        if ($quantity === 0) {
            return $this->remove($productId);
        }

        return $this->change('basketItemsUpdate', 'BasketMutation', [['id' => $productId, 'quantity' => $quantity, 'description' => null]]);
    }

    /**
     * @return array<string, mixed>
     */
    public function remove(int $productId): array
    {
        $this->validate($productId, 0, 0);

        return $this->change('basketItemsDelete', 'BasketDelete', [['id' => $productId, 'description' => null]]);
    }

    /**
     * @param  array<array-key, mixed>  $items  list of ['id' => int, 'quantity' => int]
     * @return array<string, mixed>
     */
    public function addMany(array $items): array
    {
        if ($items === [] || ! array_is_list($items) || count($items) > 50) {
            throw AhException::invalidArgument('Supply between 1 and 50 basket items.');
        }

        $seen = [];
        $payload = [];

        foreach ($items as $item) {
            $id = is_array($item) ? ($item['id'] ?? null) : null;
            $quantity = is_array($item) ? ($item['quantity'] ?? null) : null;

            if (! is_int($id) || ! is_int($quantity)) {
                throw AhException::invalidArgument('Basket IDs and quantities must be integers.');
            }

            $this->validate($id, $quantity, 1);

            if (isset($seen[$id])) {
                throw AhException::invalidArgument('Duplicate product IDs are not allowed in one basket operation.');
            }

            $seen[$id] = true;
            $payload[] = ['id' => $id, 'quantity' => $quantity, 'description' => null];
        }

        return $this->change('basketItemsAdd', 'BasketMutation', $payload);
    }

    /**
     * Like add(), but first reads the basket and refuses to change it when it belongs to an order. This is a
     * precheck, not an atomic guarantee: AH can attach an order between the read and the write.
     *
     * @return array<string, mixed>
     */
    public function addChecked(int $productId, int $quantity = 1): array
    {
        $this->validate($productId, $quantity, 1);

        return $this->checked(fn (): array => $this->add($productId, $quantity));
    }

    /**
     * Like setQuantity(), with the order precheck of addChecked().
     *
     * @return array<string, mixed>
     */
    public function setQuantityChecked(int $productId, int $quantity): array
    {
        $this->validate($productId, $quantity, 0);

        return $this->checked(fn (): array => $this->setQuantity($productId, $quantity));
    }

    /**
     * Pure check: the basket must be a plain shopping list with no order context.
     *
     * @param  array<string, mixed>  $basket  result of get()
     */
    public static function assertNoOrderContext(array $basket): void
    {
        $summary = Json::object($basket['summary'] ?? null);
        $orderItems = array_key_exists('itemsInOrder', $basket) && $basket['itemsInOrder'] === null
            ? []
            : Json::objects($basket['itemsInOrder'] ?? null);

        if (! array_key_exists('orderId', $summary) || ! array_key_exists('state', $summary)
            || $summary['orderId'] !== null || $summary['state'] !== null
            || $orderItems !== []) {
            throw new AhException(Reason::OrderProtected, 'This basket is linked to an order or its separate shopping-list context could not be established. Cart changes are blocked.');
        }
    }

    /**
     * @param  callable(): array<string, mixed>  $change
     * @return array<string, mixed>
     */
    private function checked(callable $change): array
    {
        return $this->lock->run('cart:'.$this->profile, function () use ($change): array {
            self::assertNoOrderContext($this->get());

            return $change();
        }, 'Another cart operation is running. Read the basket before retrying.');
    }

    /**
     * @param  list<array<string, int|string|null>>  $items
     * @return array<string, mixed>
     */
    private function change(string $operation, string $inputType, array $items): array
    {
        $data = $this->api->mutation('mutation SdkBasketChange($items: ['.$inputType.'!]!) { '.$operation.'(items: $items) { status errorMessage result { '.self::FIELDS.' } } }', ['items' => $items]);
        $result = Json::object($data[$operation] ?? null, outcomeUnknown: true);

        if (($result['status'] ?? null) !== 'SUCCESS') {
            throw new AhException(Reason::MutationRejected, 'AH did not confirm the basket change. Read the basket before trying again.', outcomeUnknown: true);
        }

        return Json::object($result['result'] ?? null, outcomeUnknown: true);
    }

    private function validate(int $id, int $quantity, int $minimum): void
    {
        if ($id < 1 || $quantity < $minimum || $quantity > 99) {
            throw AhException::invalidArgument('Use a positive product ID and quantity '.$minimum.'–99.');
        }
    }
}
