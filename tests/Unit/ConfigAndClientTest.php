<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit;

use NiekNijland\AlbertHeijn\AlbertHeijn;
use NiekNijland\AlbertHeijn\Config;
use NiekNijland\AlbertHeijn\Data\PageResult;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Http\Request;
use NiekNijland\AlbertHeijn\Resource\Account;
use NiekNijland\AlbertHeijn\Resource\Basket;
use NiekNijland\AlbertHeijn\Resource\Bonus;
use NiekNijland\AlbertHeijn\Resource\FavoriteLists;
use NiekNijland\AlbertHeijn\Resource\Products;
use NiekNijland\AlbertHeijn\Resource\Recipes;
use NiekNijland\AlbertHeijn\Testing\FakeAlbertHeijn;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use NiekNijland\AlbertHeijn\Website\WebsiteClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigAndClientTest extends TestCase
{
    use AhAssertions;

    public function test_defaults_match_the_documented_values(): void
    {
        $config = new Config;

        $this->assertSame('appie-ios', $config->clientId);
        $this->assertSame('Appie/9.28', $config->userAgent);
        $this->assertSame(20, $config->timeout);
        $this->assertSame(5, $config->connectTimeout);
        $this->assertSame(2, $config->readAttempts);
        $this->assertSame('https://api.ah.nl', $config->baseUrl);
        $this->assertSame('curl-impersonate', $config->curlBinary);
        $this->assertSame('chrome142', $config->browserProfile);
        $this->assertNull($config->proxy);
    }

    public function test_base_urls_lose_their_trailing_slash(): void
    {
        $this->assertSame('http://localhost:8080', (new Config(baseUrl: 'http://localhost:8080/'))->baseUrl);
        $this->assertSame('https://example.test/api', (new Config(baseUrl: 'https://example.test/api'))->baseUrl);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function invalidConfigurations(): iterable
    {
        yield 'empty client id' => [['clientId' => '']];
        yield 'client id with a colon' => [['clientId' => 'a:b']];
        yield 'empty user agent' => [['userAgent' => '']];
        yield 'user agent with a newline' => [['userAgent' => "A\nB"]];
        yield 'zero timeout' => [['timeout' => 0]];
        yield 'zero connect timeout' => [['connectTimeout' => 0]];
        yield 'empty curl binary' => [['curlBinary' => '']];
        yield 'curl binary with a newline' => [['curlBinary' => "curl\n"]];
        yield 'browser profile with a space' => [['browserProfile' => 'chrome 142']];
        yield 'empty browser profile' => [['browserProfile' => '']];
        yield 'proxy without a scheme' => [['proxy' => 'proxy.example:8000']];
        yield 'empty proxy' => [['proxy' => '']];
        yield 'proxy with a newline' => [['proxy' => "http://p\nx"]];
        yield 'base url without a scheme' => [['baseUrl' => 'api.ah.nl']];
        yield 'base url with ftp' => [['baseUrl' => 'ftp://api.ah.nl']];
        yield 'base url with credentials' => [['baseUrl' => 'https://u:p@api.ah.nl']];
        yield 'base url with a query' => [['baseUrl' => 'https://api.ah.nl?x=1']];
        yield 'base url with a space' => [['baseUrl' => 'https://api.ah.nl/a b']];
        yield 'base url without a host' => [['baseUrl' => 'https://']];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    #[DataProvider('invalidConfigurations')]
    public function test_invalid_configuration_fails_at_construction(array $arguments): void
    {
        $this->assertAhError(Reason::Configuration, static fn (): Config => new Config(...$arguments));
    }

    public function test_the_client_validates_the_profile_name(): void
    {
        $client = (new FakeAlbertHeijn)->client();

        foreach (['', 'a b', 'a/b', str_repeat('x', 65)] as $profile) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): AlbertHeijn => $client->forProfile($profile));
        }

        $this->assertSame('a_b-9', $client->forProfile('a_b-9')->profile());
    }

    public function test_for_profile_returns_a_new_client_and_never_changes_another(): void
    {
        $fake = (new FakeAlbertHeijn)->connect('alice', 'alice-token')->connect('bob', 'bob-token');
        $anonymous = $fake->client();
        $alice = $anonymous->forProfile('alice');
        $bob = $alice->forProfile('bob');
        $fake->graphql(['member' => ['id' => 1]])->graphql(['member' => ['id' => 2]])->graphql(['member' => ['id' => 3]]);

        $alice->account()->profile();
        $bob->account()->profile();
        $alice->account()->profile();

        $this->assertSame('anonymous', $anonymous->profile());
        $this->assertSame('alice', $alice->profile());
        $this->assertSame('bob', $bob->profile());
        $this->assertNotSame($anonymous, $alice);
        $this->assertSame(['Bearer alice-token', 'Bearer bob-token', 'Bearer alice-token'], array_map(static fn (Request $request): ?string => $request->header('Authorization'), $fake->transport->requests()));
        $this->assertAhError(Reason::Authentication, static fn (): array => $anonymous->account()->profile());
    }

    public function test_every_resource_accessor_returns_its_resource(): void
    {
        $client = (new FakeAlbertHeijn)->client();

        $this->assertInstanceOf(Products::class, $client->products());
        $this->assertInstanceOf(Bonus::class, $client->bonus());
        $this->assertInstanceOf(Basket::class, $client->basket());
        $this->assertInstanceOf(FavoriteLists::class, $client->favorites());
        $this->assertInstanceOf(Account::class, $client->account());
        $this->assertInstanceOf(Recipes::class, $client->recipes());
        $this->assertInstanceOf(WebsiteClient::class, $client->website());
        $this->assertSame('https://login.ah.nl/login?client_id=appie-ios&response_type=code&redirect_uri=appie%3A%2F%2Flogin-exit', $client->auth()->loginUrl());
    }

    public function test_a_client_with_default_collaborators_can_be_built_without_io(): void
    {
        $client = new AlbertHeijn;

        $this->assertSame('anonymous', $client->profile());
        $this->assertAhError(Reason::InvalidArgument, static fn (): PageResult => $client->website()->page('https://evil.example/'));
    }

    public function test_a_custom_client_id_is_used_for_the_login_url_and_token_requests(): void
    {
        $fake = new FakeAlbertHeijn(options: ['clientId' => 'my-client']);

        $this->assertStringContainsString('client_id=my-client', $fake->client()->auth()->loginUrl());
    }
}
