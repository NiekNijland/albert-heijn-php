<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Testing;

use NiekNijland\AlbertHeijn\AlbertHeijn;
use NiekNijland\AlbertHeijn\Auth\InMemoryTokenStore;
use NiekNijland\AlbertHeijn\Config;
use NiekNijland\AlbertHeijn\Http\Response;

/**
 * Everything a consumer needs to test code that uses AlbertHeijn without network, processes or sleeping: a real
 * client wired to a scripted transport, website fetcher, in-memory token store and a clock that records sleeps.
 * Anonymous and connected profiles start with usable tokens, so no token calls need scripting.
 */
final class FakeAlbertHeijn
{
    public readonly FakeTransport $transport;

    public readonly FakeWebsiteFetcher $websiteFetcher;

    public readonly FakeClock $clock;

    public readonly InMemoryTokenStore $tokens;

    private readonly AlbertHeijn $client;

    /**
     * @param  array<string, mixed>  $options  Config named arguments to override (for example readAttempts).
     */
    public function __construct(int $now = 1_800_000_000, array $options = [])
    {
        $this->transport = new FakeTransport;
        $this->websiteFetcher = new FakeWebsiteFetcher;
        $this->clock = new FakeClock($now);
        $this->tokens = new InMemoryTokenStore;
        $this->tokens->put('anonymous', TokenSetFactory::make('fake-anonymous-token', null, $now + 7200, false));

        $this->client = new AlbertHeijn(new Config(...[
            ...$options,
            'transport' => $this->transport,
            'websiteFetcher' => $this->websiteFetcher,
            'tokenStore' => $this->tokens,
            'clock' => $this->clock,
        ]));
    }

    public function client(string $profile = 'anonymous'): AlbertHeijn
    {
        return $profile === 'anonymous' ? $this->client : $this->client->forProfile($profile);
    }

    /**
     * Stores a usable member token for a profile.
     */
    public function connect(string $profile = 'personal', string $accessToken = 'fake-access-token', ?string $refreshToken = 'fake-refresh-token'): self
    {
        $this->tokens->put($profile, TokenSetFactory::make($accessToken, $refreshToken, $this->clock->now() + 7200));

        return $this;
    }

    /**
     * Queues a JSON response for a path.
     *
     * @param  array<array-key, mixed>|object  $payload
     */
    public function respond(string $path, array|object $payload, int $status = 200): self
    {
        $this->transport->on($path, Response::json($payload, $status));

        return $this;
    }

    /**
     * Queues a successful GraphQL response carrying $data.
     *
     * @param  array<string, mixed>  $data
     */
    public function graphql(array $data): self
    {
        return $this->respond('/graphql', ['data' => $data]);
    }

    /**
     * Queues a search response for the given raw product cards (see ProductFactory::card()).
     *
     * @param  list<array<string, mixed>>  $cards
     */
    public function seedSearch(array $cards, int $number = 0, int $totalPages = 1): self
    {
        return $this->respond('/mobile-services/product/search/v2', ProductPageFactory::payload($cards, $number, totalPages: $totalPages));
    }

    /**
     * Queues the GraphQL answer to products()->get(): a product as ProductFactory::graphql() builds it, or null
     * for an unknown product (reason not_found).
     *
     * @param  array<string, mixed>|null  $product
     */
    public function seedProduct(?array $product): self
    {
        return $this->graphql(['product' => $product]);
    }

    /**
     * Queues the REST answer to products()->many(): raw product cards (see ProductFactory::card()) in input order.
     *
     * @param  list<array<string, mixed>>  $cards
     */
    public function seedProducts(array $cards): self
    {
        return $this->respond('/mobile-services/product/search/v2/products', $cards);
    }

    /**
     * Queues an HTML page for the website fetcher.
     */
    public function seedPage(string $html, int $status = 200): self
    {
        $this->websiteFetcher->queueHtml($html, $status);

        return $this;
    }
}
