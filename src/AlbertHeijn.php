<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn;

use NiekNijland\AlbertHeijn\Auth\Authentication;
use NiekNijland\AlbertHeijn\Auth\InMemoryTokenStore;
use NiekNijland\AlbertHeijn\Http\ApiClient;
use NiekNijland\AlbertHeijn\Http\ApiTransport;
use NiekNijland\AlbertHeijn\Http\GuzzleTransport;
use NiekNijland\AlbertHeijn\Resource\Account;
use NiekNijland\AlbertHeijn\Resource\Basket;
use NiekNijland\AlbertHeijn\Resource\Bonus;
use NiekNijland\AlbertHeijn\Resource\Categories;
use NiekNijland\AlbertHeijn\Resource\Delivery;
use NiekNijland\AlbertHeijn\Resource\FavoriteLists;
use NiekNijland\AlbertHeijn\Resource\Products;
use NiekNijland\AlbertHeijn\Resource\Recipes;
use NiekNijland\AlbertHeijn\Resource\Search;
use NiekNijland\AlbertHeijn\Resource\Stores;
use NiekNijland\AlbertHeijn\Support\ClockInterface;
use NiekNijland\AlbertHeijn\Support\KeyedLock;
use NiekNijland\AlbertHeijn\Support\ProfileName;
use NiekNijland\AlbertHeijn\Support\SystemClock;
use NiekNijland\AlbertHeijn\Website\CurlImpersonateFetcher;
use NiekNijland\AlbertHeijn\Website\PageParser;
use NiekNijland\AlbertHeijn\Website\WebsiteClient;

/**
 * Unofficial client for Albert Heijn's mobile API and public website. Reads and basket/favourite-list writes only.
 * A client is bound to one profile; forProfile() returns another client that shares the configuration, token store
 * and clock.
 */
final class AlbertHeijn
{
    private readonly ClockInterface $clock;

    private readonly Authentication $auth;

    private readonly WebsiteClient $website;

    private readonly KeyedLock $cartLock;

    private readonly ApiTransport $transport;

    private ApiClient $api;

    private string $profile = ProfileName::ANONYMOUS;

    public function __construct(Config $config = new Config)
    {
        $this->clock = $config->clock ?? new SystemClock;
        $this->transport = new ApiTransport($config->transport ?? new GuzzleTransport, $this->clock, $config);
        $this->auth = new Authentication($config->tokenStore ?? new InMemoryTokenStore, $this->transport, $this->clock, $config->clientId);
        $this->website = new WebsiteClient($config->websiteFetcher ?? CurlImpersonateFetcher::fromConfig($config), new PageParser, $this->clock, $config);
        $this->cartLock = new KeyedLock;
        $this->api = new ApiClient($this->auth, $this->transport, $this->profile);
    }

    /**
     * Returns a separate client; never changes another client's account context.
     */
    public function forProfile(string $profile): self
    {
        ProfileName::assertValid($profile);

        $client = clone $this;
        $client->profile = $profile;
        $client->api = new ApiClient($this->auth, $this->transport, $profile);

        return $client;
    }

    public function profile(): string
    {
        return $this->profile;
    }

    public function auth(): Authentication
    {
        return $this->auth;
    }

    public function products(): Products
    {
        return new Products($this->api);
    }

    public function bonus(): Bonus
    {
        return new Bonus($this->api, $this->clock);
    }

    public function basket(): Basket
    {
        return new Basket($this->api, $this->cartLock, $this->profile);
    }

    public function favorites(): FavoriteLists
    {
        return new FavoriteLists($this->api);
    }

    public function account(): Account
    {
        return new Account($this->api);
    }

    public function recipes(): Recipes
    {
        return new Recipes($this->api);
    }

    public function categories(): Categories
    {
        return new Categories($this->api);
    }

    public function stores(): Stores
    {
        return new Stores($this->api);
    }

    public function delivery(): Delivery
    {
        return new Delivery($this->api);
    }

    public function search(): Search
    {
        return new Search($this->api);
    }

    public function website(): WebsiteClient
    {
        return $this->website;
    }
}
