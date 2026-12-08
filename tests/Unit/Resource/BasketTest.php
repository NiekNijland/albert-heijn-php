<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Resource;

use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Http\Request;
use NiekNijland\AlbertHeijn\Http\Response;
use NiekNijland\AlbertHeijn\Resource\Basket;
use NiekNijland\AlbertHeijn\Testing\FakeAlbertHeijn;
use NiekNijland\AlbertHeijn\Testing\FakeTransport;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

final class BasketTest extends TestCase
{
    use AhAssertions;

    private const FREE_BASKET = ['summary' => ['orderId' => null, 'state' => null, 'quantity' => 2], 'itemsInList' => [['id' => 1, 'quantity' => 2]], 'itemsInOrder' => []];

    private function fake(): FakeAlbertHeijn
    {
        return (new FakeAlbertHeijn)->connect();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function bodies(FakeAlbertHeijn $fake): array
    {
        return array_map(static fn (Request $request): array => FakeTransport::body($request), $fake->transport->requests());
    }

    public function test_get_reads_the_basket_with_the_fixed_field_selection(): void
    {
        $fake = $this->fake();
        $fake->graphql(['basket' => self::FREE_BASKET]);

        $this->assertSame(2, $fake->client('personal')->basket()->get()['summary']['quantity']);
        $this->assertSame('query SdkBasket { basket { summary { orderId state quantity price { totalPrice { amount } discount { amount } } } itemsInList { id quantity } itemsInOrder { id quantity isClosed } } }', $this->bodies($fake)[0]['query']);
    }

    public function test_add_update_and_remove_use_distinct_operations(): void
    {
        $fake = $this->fake();
        $fake->graphql(['basketItemsAdd' => ['status' => 'SUCCESS', 'result' => ['itemsInList' => [['id' => 129400, 'quantity' => 3]]]]]);
        $fake->graphql(['basketItemsUpdate' => ['status' => 'SUCCESS', 'result' => ['itemsInList' => [['id' => 129400, 'quantity' => 2]]]]]);
        $fake->graphql(['basketItemsDelete' => ['status' => 'SUCCESS', 'result' => ['itemsInList' => []]]]);
        $fake->graphql(['basketItemsDelete' => ['status' => 'SUCCESS', 'result' => ['itemsInList' => []]]]);
        $basket = $fake->client('personal')->basket();

        $this->assertSame(3, $basket->add(129400, 1)['itemsInList'][0]['quantity']);
        $this->assertSame(2, $basket->setQuantity(129400, 2)['itemsInList'][0]['quantity']);
        $this->assertSame([], $basket->setQuantity(129400, 0)['itemsInList']);
        $this->assertSame([], $basket->remove(129400)['itemsInList']);

        $bodies = $this->bodies($fake);
        $this->assertStringContainsString('mutation SdkBasketChange($items: [BasketMutation!]!) { basketItemsAdd(items: $items) { status errorMessage result { summary', $bodies[0]['query']);
        $this->assertSame([['id' => 129400, 'quantity' => 1, 'description' => null]], $bodies[0]['variables']['items']);
        $this->assertStringContainsString('basketItemsUpdate(items: $items)', $bodies[1]['query']);
        $this->assertSame(2, $bodies[1]['variables']['items'][0]['quantity']);
        $this->assertStringContainsString('[BasketDelete!]!', $bodies[2]['query']);
        $this->assertSame([['id' => 129400, 'description' => null]], $bodies[2]['variables']['items']);
        $this->assertStringContainsString('basketItemsDelete(', $bodies[3]['query']);
    }

    public function test_add_many_sends_one_mutation_with_every_item(): void
    {
        $fake = $this->fake();
        $fake->graphql(['basketItemsAdd' => ['status' => 'SUCCESS', 'result' => ['itemsInList' => []]]]);

        $fake->client('personal')->basket()->addMany([['id' => 129400, 'quantity' => 1], ['id' => 4160, 'quantity' => 2]]);

        $this->assertCount(1, $fake->transport->requests());
        $this->assertSame([['id' => 129400, 'quantity' => 1, 'description' => null], ['id' => 4160, 'quantity' => 2, 'description' => null]], $this->bodies($fake)[0]['variables']['items']);
    }

    public function test_invalid_input_sends_no_request(): void
    {
        $fake = $this->fake();
        $basket = $fake->client('personal')->basket();
        $tooMany = array_map(static fn (int $id): array => ['id' => $id, 'quantity' => 1], range(1, 51));

        foreach ([[], [['id' => 1, 'quantity' => 1], ['id' => 1, 'quantity' => 2]], [['id' => 1, 'quantity' => -1]], [['id' => 1, 'quantity' => 100]], [['id' => 0, 'quantity' => 1]], [['id' => '1', 'quantity' => 1]], [['id' => 1]], ['x'], ['a' => ['id' => 1, 'quantity' => 1]], [['id' => 1, 'quantity' => 0]], $tooMany] as $items) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): array => $basket->addMany($items));
        }

        $this->assertAhError(Reason::InvalidArgument, static fn (): array => $basket->add(0));
        $this->assertAhError(Reason::InvalidArgument, static fn (): array => $basket->add(1, 0));
        $this->assertAhError(Reason::InvalidArgument, static fn (): array => $basket->add(1, 100));
        $this->assertAhError(Reason::InvalidArgument, static fn (): array => $basket->setQuantity(1, 100));
        $this->assertAhError(Reason::InvalidArgument, static fn (): array => $basket->setQuantity(1, -1));
        $this->assertAhError(Reason::InvalidArgument, static fn (): array => $basket->remove(0));
        $this->assertAhError(Reason::InvalidArgument, static fn (): array => $basket->addChecked(0));
        $this->assertAhError(Reason::InvalidArgument, static fn (): array => $basket->setQuantityChecked(1, 100));
        $this->assertSame([], $fake->transport->requests());
    }

    public function test_the_validation_message_states_the_allowed_quantity_range(): void
    {
        $basket = $this->fake()->client('personal')->basket();

        $this->assertSame('Use a positive product ID and quantity 1–99.', $this->assertAhError(Reason::InvalidArgument, static fn (): array => $basket->add(1, 0))->getMessage());
        $this->assertSame('Use a positive product ID and quantity 0–99.', $this->assertAhError(Reason::InvalidArgument, static fn (): array => $basket->setQuantity(1, 100))->getMessage());
    }

    public function test_unconfirmed_mutations_are_rejected_with_an_unknown_outcome(): void
    {
        $fake = $this->fake();
        $fake->graphql(['basketItemsAdd' => ['status' => 'FAILURE', 'errorMessage' => 'private']]);
        $fake->graphql(['basketItemsAdd' => ['errorMessage' => 'private']]);

        foreach (range(1, 2) as $_) {
            $error = $this->assertAhError(Reason::MutationRejected, static fn (): array => $fake->client('personal')->basket()->add(1));

            $this->assertTrue($error->outcomeUnknown);
            $this->assertSame('AH did not confirm the basket change. Read the basket before trying again.', $error->getMessage());
        }
    }

    public function test_checked_changes_read_the_basket_first_and_then_write_once(): void
    {
        $fake = $this->fake();
        $fake->graphql(['basket' => self::FREE_BASKET]);
        $fake->graphql(['basketItemsAdd' => ['status' => 'SUCCESS', 'result' => ['itemsInList' => [['id' => 7, 'quantity' => 1]]]]]);
        $fake->graphql(['basket' => [...self::FREE_BASKET, 'itemsInOrder' => null]]);
        $fake->graphql(['basketItemsUpdate' => ['status' => 'SUCCESS', 'result' => ['itemsInList' => []]]]);
        $basket = $fake->client('personal')->basket();

        $this->assertSame(7, $basket->addChecked(7)['itemsInList'][0]['id']);
        $this->assertSame([], $basket->setQuantityChecked(7, 3)['itemsInList']);

        $names = array_map(static fn (array $body): string => preg_match('/^(?:query|mutation) (\w+)/', (string) $body['query'], $match) === 1 ? $match[1] : '', $this->bodies($fake));
        $this->assertSame(['SdkBasket', 'SdkBasketChange', 'SdkBasket', 'SdkBasketChange'], $names);
        $this->assertStringContainsString('basketItemsUpdate', $this->bodies($fake)[3]['query']);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function protectedBaskets(): iterable
    {
        yield 'order id' => [['summary' => ['orderId' => 123, 'state' => null], 'itemsInOrder' => []]];
        yield 'order state' => [['summary' => ['orderId' => null, 'state' => 'OPEN'], 'itemsInOrder' => []]];
        yield 'items in order' => [['summary' => ['orderId' => null, 'state' => null], 'itemsInOrder' => [['id' => 1, 'quantity' => 1, 'isClosed' => false]]]];
        yield 'missing order id' => [['summary' => ['state' => null], 'itemsInOrder' => []]];
        yield 'missing state' => [['summary' => ['orderId' => null], 'itemsInOrder' => []]];
        yield 'empty summary' => [['summary' => [], 'itemsInOrder' => []]];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('protectedBaskets')]
    public function test_checked_changes_are_blocked_for_baskets_with_an_order_context(array $payload): void
    {
        $fake = $this->fake();
        $fake->graphql(['basket' => $payload])->graphql(['basket' => $payload]);
        $basket = $fake->client('personal')->basket();

        $error = $this->assertAhError(Reason::OrderProtected, static fn (): array => $basket->addChecked(1));
        $this->assertAhError(Reason::OrderProtected, static fn (): array => $basket->setQuantityChecked(1, 2));

        $this->assertSame('This basket is linked to an order or its separate shopping-list context could not be established. Cart changes are blocked.', $error->getMessage());
        $this->assertFalse($error->outcomeUnknown);
        $this->assertCount(2, $fake->transport->requests(), 'only the two reads may have been sent');
        $this->assertSame([], array_filter($this->bodies($fake), static fn (array $body): bool => str_starts_with((string) $body['query'], 'mutation')));
    }

    public function test_checked_changes_reject_unexpected_basket_shapes_without_writing(): void
    {
        $fake = $this->fake();
        $fake->graphql(['basket' => ['summary' => ['orderId' => null, 'state' => null]]]);
        $fake->graphql(['basket' => ['itemsInOrder' => []]]);
        $fake->graphql(['basket' => ['summary' => ['orderId' => null, 'state' => null], 'itemsInOrder' => 'x']]);

        foreach (range(1, 3) as $_) {
            $this->assertAhError(Reason::InvalidResponse, static fn (): array => $fake->client('personal')->basket()->addChecked(1));
        }

        $this->assertCount(3, $fake->transport->requests());
    }

    public function test_the_order_check_is_available_as_a_pure_function(): void
    {
        Basket::assertNoOrderContext(self::FREE_BASKET);
        Basket::assertNoOrderContext(['summary' => ['orderId' => null, 'state' => null], 'itemsInOrder' => null]);

        $this->assertAhError(Reason::OrderProtected, static fn () => Basket::assertNoOrderContext(['summary' => ['orderId' => 'x', 'state' => null], 'itemsInOrder' => []]));
        $this->assertAhError(Reason::InvalidResponse, static fn () => Basket::assertNoOrderContext([]));
    }

    public function test_checked_changes_need_a_connected_profile(): void
    {
        $fake = $this->fake();

        $this->assertAhError(Reason::Authentication, static fn (): array => $fake->client()->basket()->addChecked(1));
        $this->assertSame([], $fake->transport->requests());
    }

    public function test_a_concurrent_checked_change_on_the_same_profile_fails_fast(): void
    {
        $fake = $this->fake();
        $client = $fake->client('personal');
        $inner = null;
        $fake->transport->on('/graphql', function () use ($client, &$inner): Response {
            try {
                $client->basket()->addChecked(2);
            } catch (Throwable $exception) {
                $inner = $exception;
            }

            return Response::json(['data' => ['basket' => self::FREE_BASKET]]);
        }, Response::json(['data' => ['basketItemsAdd' => ['status' => 'SUCCESS', 'result' => ['itemsInList' => []]]]]));

        $client->basket()->addChecked(1);

        $this->assertInstanceOf(AhException::class, $inner);
        $this->assertSame(Reason::TokenBusy, $inner->reason);
        $this->assertSame('Another cart operation is running. Read the basket before retrying.', $inner->getMessage());
        $this->assertCount(2, $fake->transport->requests());
    }

    public function test_different_profiles_do_not_block_each_other(): void
    {
        $fake = $this->fake()->connect('second');
        $second = $fake->client('second');
        $success = Response::json(['data' => ['basketItemsAdd' => ['status' => 'SUCCESS', 'result' => ['itemsInList' => []]]]]);
        $free = Response::json(['data' => ['basket' => self::FREE_BASKET]]);
        $fake->transport->queue(function () use ($second, $free): Response {
            $second->basket()->addChecked(2);

            return $free;
        }, $free, $success, $success);

        $fake->client('personal')->basket()->addChecked(1);

        $this->assertCount(4, $fake->transport->requests());
    }
}
