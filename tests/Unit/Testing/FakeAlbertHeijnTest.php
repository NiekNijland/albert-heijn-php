<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Testing;

use LogicException;
use NiekNijland\AlbertHeijn\Data\Product;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Http\ConnectionException;
use NiekNijland\AlbertHeijn\Http\Request;
use NiekNijland\AlbertHeijn\Http\Response;
use NiekNijland\AlbertHeijn\Testing\FakeAlbertHeijn;
use NiekNijland\AlbertHeijn\Testing\FakeClock;
use NiekNijland\AlbertHeijn\Testing\FakeTransport;
use NiekNijland\AlbertHeijn\Testing\FakeWebsiteFetcher;
use NiekNijland\AlbertHeijn\Testing\ProductFactory;
use NiekNijland\AlbertHeijn\Testing\ProductPageFactory;
use NiekNijland\AlbertHeijn\Testing\TokenSetFactory;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use NiekNijland\AlbertHeijn\Website\WebsiteResponse;
use PHPUnit\Framework\TestCase;

final class FakeAlbertHeijnTest extends TestCase
{
    use AhAssertions;

    public function test_search_and_product_helpers_drive_a_real_client(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->seedSearch([ProductFactory::card(5, 'Kaas', 4.5, true)], totalPages: 3);
        $fake->seedProduct(ProductFactory::graphql(5, 'Kaas', 4.5, ['gtin' => '1']));
        $fake->seedProduct(null);

        $page = $fake->client()->products()->search();
        $product = $fake->client()->products()->get(5);

        $this->assertSame(450, $page->products[0]->priceCents);
        $this->assertTrue($page->products[0]->isBonus);
        $this->assertTrue($page->hasNextPage());
        $this->assertSame('1', $product->tradeItem['gtin'] ?? null);
        $this->assertAhError(Reason::NotFound, static fn (): Product => $fake->client()->products()->get(6));
    }

    public function test_many_and_phase_two_responses_can_be_seeded(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->seedProducts([ProductFactory::card(1), ProductFactory::card(2)])->graphql(['productTopLevelTaxonomies' => [['id' => 1, 'name' => 'A', 'slug' => 'a']]]);

        $this->assertSame([1, 2], array_map(static fn (Product $product): int => $product->id, $fake->client()->products()->many([1, 2])));
        $this->assertSame('a', $fake->client()->categories()->topLevel()[0]['slug']);
    }

    public function test_the_graphql_product_factory_maps_discount_and_nutri_score(): void
    {
        $product = Product::fromGraphql(ProductFactory::graphql(7, 'Melk', 0.99, was: 1.29, discount: '2e Halve Prijs', nutriScore: 'B'));

        $this->assertTrue($product->isBonus);
        $this->assertSame('2e Halve Prijs', $product->bonusDescription);
        $this->assertSame(129, $product->previousPriceCents);
        $this->assertSame('B', $product->nutriScore);
        $this->assertSame('Groente, aardappelen', $product->category);
    }

    public function test_connected_profiles_work_without_token_calls_and_sleeps_are_recorded_not_slept(): void
    {
        $fake = (new FakeAlbertHeijn)->connect('personal');
        $fake->graphql(['member' => ['id' => 1]]);
        $fake->transport->on('/mobile-services/bonuspage/v3/metadata', new ConnectionException, Response::json(['periods' => []]));

        $fake->client('personal')->account()->profile();
        $fake->client()->bonus()->periods();

        $this->assertSame([250], $fake->clock->sleeps());
        $this->assertSame([], $fake->transport->requestsTo('/mobile-auth/v1/auth/token/anonymous'));
    }

    public function test_pages_are_served_by_the_fake_fetcher(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->seedPage('<html><title>AH</title></html>');

        $this->assertSame('AH', $fake->client()->website()->page('/producten')->title);
    }

    public function test_fakes_fail_loudly_without_a_scripted_response(): void
    {
        $fake = new FakeAlbertHeijn;

        $this->expectException(LogicException::class);
        $fake->client()->website()->page('/producten');
    }

    public function test_the_fake_transport_orders_routes_queue_and_fixed_responses(): void
    {
        $transport = new FakeTransport;
        $transport->on('/graphql', Response::json(['route' => 1]));
        $transport->queue(Response::json(['queue' => 1]));
        $transport->always('/mobile-services/x', Response::json(['fixed' => 1]));
        $request = new Request('POST', 'https://api.ah.nl/graphql', body: '{"a":1}');
        $other = new Request('GET', 'https://api.ah.nl/mobile-services/x');

        $this->assertSame('{"route":1}', $transport->send($request)->body);
        $this->assertSame('{"queue":1}', $transport->send($request)->body);
        $this->assertSame('{"fixed":1}', $transport->send($other)->body);
        $this->assertSame('{"fixed":1}', $transport->send($other)->body);
        $this->assertCount(2, $transport->requestsTo('/graphql'));
        $this->assertSame(['a' => 1], FakeTransport::body($request));
        $this->assertSame([], FakeTransport::body($other));
    }

    public function test_the_fake_fetcher_supports_closures_and_exceptions(): void
    {
        $fetcher = new FakeWebsiteFetcher;
        $fetcher->queue(static fn (string $url): WebsiteResponse => new WebsiteResponse(200, $url), new ConnectionException);

        $this->assertSame('https://x', $fetcher->fetch('https://x', '/jar')->body);
        $this->expectException(ConnectionException::class);
        $fetcher->fetch('https://y', '/jar');
    }

    public function test_the_fake_clock_advances_with_sleeps(): void
    {
        $clock = new FakeClock(100);

        $clock->sleepMilliseconds(1500);
        $clock->sleepMilliseconds(600);

        $this->assertSame(102, $clock->now());
        $this->assertSame([1500, 600], $clock->sleeps());
        $clock->setNow(5);
        $this->assertSame(5, $clock->now());
    }

    public function test_factories_build_valid_objects(): void
    {
        $this->assertSame(129400, ProductFactory::make()->id);
        $this->assertSame(5, ProductFactory::make(id: 5)->id);
        $this->assertSame(1, count(ProductPageFactory::make()->products));
        $this->assertTrue(TokenSetFactory::make()->authenticated);
        $this->assertSame(129400, Product::fromArray(ProductFactory::card())->id);
        $this->assertSame(129400, Product::fromGraphql(ProductFactory::graphql())->id);
    }
}
