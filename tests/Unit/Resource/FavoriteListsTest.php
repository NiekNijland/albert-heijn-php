<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Resource;

use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Http\Request;
use NiekNijland\AlbertHeijn\Testing\FakeAlbertHeijn;
use NiekNijland\AlbertHeijn\Testing\FakeTransport;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use PHPUnit\Framework\TestCase;

final class FavoriteListsTest extends TestCase
{
    use AhAssertions;

    public function test_mutations_use_list_item_ids_and_check_success(): void
    {
        $fake = (new FakeAlbertHeijn)->connect();
        $fake->graphql(['favoriteListAddV2' => ['status' => 'SUCCESS', 'result' => ['id' => 'LIST-1', 'description' => 'Weekmenu']]]);
        $fake->graphql(['favoriteListProductsAddV2' => ['status' => 'SUCCESS']]);
        $fake->graphql(['favoriteListProductsDeleteV2' => ['status' => 'SUCCESS']]);
        $favorites = $fake->client('personal')->favorites();

        $list = $favorites->create('Weekmenu');
        $favorites->addProduct('list-1', 129400, 2);
        $favorites->removeItems($list['id'], ['item-7']);

        $this->assertSame('LIST-1', $list['id']);
        $bodies = array_map(static fn (Request $request): array => FakeTransport::body($request), $fake->transport->requests());
        $this->assertSame(['name' => 'Weekmenu'], $bodies[0]['variables']);
        $this->assertSame(['id' => 'LIST-1', 'products' => [['productId' => 129400, 'quantity' => 2]]], $bodies[1]['variables']);
        $this->assertStringContainsString('favoriteListProductsDeleteV2', $bodies[2]['query']);
        $this->assertSame(['id' => 'LIST-1', 'items' => ['ITEM-7']], $bodies[2]['variables']);
        $this->assertCount(3, $bodies);
    }

    public function test_all_and_get_read_lists_and_upper_case_the_requested_id(): void
    {
        $fake = (new FakeAlbertHeijn)->connect();
        $fake->graphql(['favoriteListV2' => [['id' => 'A', 'items' => []], ['id' => 'B', 'items' => []]]]);
        $fake->graphql(['favoriteListV2' => [['id' => 'ABC-1', 'items' => [['id' => 'I1', 'productId' => 5, 'quantity' => 1]]]]]);
        $favorites = $fake->client('personal')->favorites();

        $this->assertCount(2, $favorites->all());
        $this->assertSame('I1', $favorites->get('abc-1')['items'][0]['id']);
        $this->assertSame('{"ids":[]}', json_encode(FakeTransport::body($fake->transport->requests()[0])['variables']));
        $this->assertSame(['ids' => ['ABC-1']], FakeTransport::body($fake->transport->requests()[1])['variables']);
    }

    public function test_a_missing_list_is_not_found(): void
    {
        $fake = (new FakeAlbertHeijn)->connect();
        $fake->graphql(['favoriteListV2' => []]);

        $error = $this->assertAhError(Reason::NotFound, static fn (): array => $fake->client('personal')->favorites()->get('abc'));

        $this->assertSame('AH did not return the requested favorite list.', $error->getMessage());
    }

    public function test_invalid_input_sends_no_request(): void
    {
        $fake = (new FakeAlbertHeijn)->connect();
        $favorites = $fake->client('personal')->favorites();

        foreach (['', '   ', str_repeat('a', 101)] as $name) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): array => $favorites->create($name));
        }

        foreach (['', 'a b', 'a_b', str_repeat('a', 101), "ab\n"] as $id) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): array => $favorites->get($id));
        }

        $this->assertAhError(Reason::InvalidArgument, static fn () => $favorites->addProduct('abc', 0));
        $this->assertAhError(Reason::InvalidArgument, static fn () => $favorites->addProduct('abc', 1, 100));
        $this->assertAhError(Reason::InvalidArgument, static fn () => $favorites->addProduct('a b', 1));
        $this->assertAhError(Reason::InvalidArgument, static fn () => $favorites->removeItems('abc', []));
        $this->assertAhError(Reason::InvalidArgument, static fn () => $favorites->removeItems('abc', array_fill(0, 51, 'x')));
        $this->assertAhError(Reason::InvalidArgument, static fn () => $favorites->removeItems('abc', ['a' => 'x']));
        $this->assertAhError(Reason::InvalidArgument, static fn () => $favorites->removeItems('abc', [5]));
        $this->assertAhError(Reason::InvalidArgument, static fn () => $favorites->removeItems('abc', ['bad id']));
        $this->assertSame([], $fake->transport->requests());
    }

    public function test_unconfirmed_changes_are_rejected_with_an_unknown_outcome(): void
    {
        $fake = (new FakeAlbertHeijn)->connect();
        $fake->graphql(['favoriteListAddV2' => ['status' => 'FAILURE']]);
        $fake->graphql(['favoriteListProductsAddV2' => ['errorMessage' => 'private']]);
        $fake->graphql(['favoriteListProductsDeleteV2' => null]);
        $favorites = $fake->client('personal')->favorites();

        $first = $this->assertAhError(Reason::MutationRejected, static fn (): array => $favorites->create('Lijst'));
        $this->assertAhError(Reason::MutationRejected, static fn () => $favorites->addProduct('abc', 1));
        $third = $this->assertAhError(Reason::InvalidResponse, static fn () => $favorites->removeItems('abc', ['x']));

        $this->assertTrue($first->outcomeUnknown);
        $this->assertSame('AH did not confirm the favorite-list change. Read the list before retrying.', $first->getMessage());
        $this->assertTrue($third->outcomeUnknown);
    }

    public function test_a_malformed_creation_response_preserves_the_unknown_outcome_without_replaying(): void
    {
        $fake = (new FakeAlbertHeijn)->connect();
        $fake->graphql(['favoriteListAddV2' => ['status' => 'SUCCESS', 'result' => null]]);

        $error = $this->assertAhError(Reason::InvalidResponse, static fn (): array => $fake->client('personal')->favorites()->create('Weekmenu'));

        $this->assertTrue($error->outcomeUnknown);
        $this->assertCount(1, $fake->transport->requests());
    }

    public function test_favorites_need_a_connected_profile(): void
    {
        $fake = new FakeAlbertHeijn;

        $this->assertAhError(Reason::Authentication, static fn (): array => $fake->client()->favorites()->all());
        $this->assertAhError(Reason::Authentication, static fn (): array => $fake->client()->favorites()->create('x'));
        $this->assertSame([], $fake->transport->requests());
    }
}
