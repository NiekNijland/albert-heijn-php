<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Resource;

use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Http\ApiClient;
use NiekNijland\AlbertHeijn\Support\Json;

final readonly class Account
{
    public function __construct(private ApiClient $api) {}

    /**
     * @return array<string, mixed>
     */
    public function profile(): array
    {
        $data = $this->api->query('query SdkMember { member { id name { first last } } }', member: true);

        return Json::object($data['member'] ?? null);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function receipts(int $offset = 0, int $limit = 20): array
    {
        if ($offset < 0 || $limit < 1 || $limit > 100) {
            throw AhException::invalidArgument('Use offset >= 0 and limit 1–100.');
        }

        $data = $this->api->query('query SdkReceipts($offset: Int!, $limit: Int!) { posReceiptsPage(pagination: {offset: $offset, limit: $limit}) { posReceipts { id dateTime totalAmount { amount } } } }', ['offset' => $offset, 'limit' => $limit], true);
        $page = Json::object($data['posReceiptsPage'] ?? null);

        return Json::objects($page['posReceipts'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    public function receipt(string $id): array
    {
        if (mb_trim($id) === '' || mb_strlen($id) > 200) {
            throw AhException::invalidArgument('Supply a receipt ID from receipts().');
        }

        $data = $this->api->query('query SdkReceipt($id: String!) { posReceiptDetails(id: $id) { id products { id quantity name price { amount } amount { amount } } discounts { name amount { amount } } } }', ['id' => $id], true);

        return Json::object($data['posReceiptDetails'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    public function activeOrder(): array
    {
        return Json::object($this->api->get('/mobile-services/order/v1/summaries/active', ['sortBy' => 'DEFAULT'], true));
    }
}
