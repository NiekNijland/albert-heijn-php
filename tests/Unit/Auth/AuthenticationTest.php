<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Auth;

use NiekNijland\AlbertHeijn\AlbertHeijn;
use NiekNijland\AlbertHeijn\Auth\Authentication;
use NiekNijland\AlbertHeijn\Auth\LockerInterface;
use NiekNijland\AlbertHeijn\Auth\TokenStoreInterface;
use NiekNijland\AlbertHeijn\Config;
use NiekNijland\AlbertHeijn\Data\TokenSet;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Http\Response;
use NiekNijland\AlbertHeijn\Testing\FakeAlbertHeijn;
use NiekNijland\AlbertHeijn\Testing\FakeClock;
use NiekNijland\AlbertHeijn\Testing\FakeTransport;
use NiekNijland\AlbertHeijn\Testing\FakeWebsiteFetcher;
use NiekNijland\AlbertHeijn\Testing\TokenSetFactory;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use PHPUnit\Framework\TestCase;

final class AuthenticationTest extends TestCase
{
    use AhAssertions;

    private const NOW = 1_800_000_000;

    private const TOKEN = '/mobile-auth/v1/auth/token';

    private const REFRESH = '/mobile-auth/v1/auth/token/refresh';

    private const ANONYMOUS = '/mobile-auth/v1/auth/token/anonymous';

    private function authWithStore(TokenStoreInterface $store): Authentication
    {
        $client = new AlbertHeijn(new Config(transport: new FakeTransport, websiteFetcher: new FakeWebsiteFetcher, tokenStore: $store, clock: new FakeClock(self::NOW)));

        return $client->auth();
    }

    public function test_login_url_uses_rfc3986_encoding_in_the_documented_order(): void
    {
        $fake = new FakeAlbertHeijn;

        $this->assertSame('https://login.ah.nl/login?client_id=appie-ios&response_type=code&redirect_uri=appie%3A%2F%2Flogin-exit', $fake->client()->auth()->loginUrl());
    }

    public function test_login_stores_member_tokens_and_logout_only_removes_the_selected_profile(): void
    {
        $fake = (new FakeAlbertHeijn(self::NOW))->connect('other');
        $fake->transport->on(self::TOKEN, Response::json(['access_token' => 'member', 'refresh_token' => 'refresh', 'expires_in' => 7200]));
        $auth = $fake->client()->auth();

        $auth->login('personal', 'one-time-code');

        $stored = $fake->tokens->get('personal');
        $this->assertInstanceOf(TokenSet::class, $stored);
        $this->assertTrue($stored->authenticated);
        $this->assertSame('refresh', $stored->refreshToken);
        $this->assertSame(self::NOW + 7200, $stored->expiresAt);
        $body = FakeTransport::body($fake->transport->requests()[0]);
        $this->assertSame(['clientId' => 'appie-ios', 'code' => 'one-time-code'], $body);
        $this->assertNull($fake->transport->requests()[0]->header('Authorization'));

        $auth->logout('personal');

        $this->assertNull($fake->tokens->get('personal'));
        $this->assertInstanceOf(TokenSet::class, $fake->tokens->get('other'));
    }

    public function test_login_refuses_urls_blank_codes_and_reserved_or_invalid_profiles_before_any_request(): void
    {
        $fake = new FakeAlbertHeijn;
        $auth = $fake->client()->auth();

        foreach ([['personal', 'appie://login-exit?code=abc'], ['personal', 'https://login.ah.nl/?code=1'], ['personal', ''], ['personal', "  \t"], ['anonymous', 'code'], ['bad profile', 'code']] as [$profile, $code]) {
            $this->assertAhError(Reason::InvalidArgument, static fn () => $auth->login($profile, $code));
        }

        $this->assertSame([], $fake->transport->requests());
    }

    public function test_import_refresh_token_exchanges_the_token_and_validates_input(): void
    {
        $fake = new FakeAlbertHeijn(self::NOW);
        $fake->transport->on(self::REFRESH, Response::json(['access_token' => 'access', 'refresh_token' => 'rotated', 'expires_in' => 3600]));
        $auth = $fake->client()->auth();

        $this->assertAhError(Reason::InvalidArgument, static fn () => $auth->importRefreshToken('personal', ' '));
        $this->assertAhError(Reason::InvalidArgument, static fn () => $auth->importRefreshToken('anonymous', 'token'));
        $this->assertSame([], $fake->transport->requests());

        $auth->importRefreshToken('personal', 'old-refresh');

        $this->assertSame(['clientId' => 'appie-ios', 'refreshToken' => 'old-refresh'], FakeTransport::body($fake->transport->requests()[0]));
        $this->assertSame('rotated', $fake->tokens->get('personal')?->refreshToken);
        $this->assertTrue($fake->tokens->get('personal')->authenticated ?? false);
    }

    public function test_expired_member_tokens_rotate_once_and_are_then_reused(): void
    {
        $fake = new FakeAlbertHeijn(self::NOW);
        $fake->tokens->put('personal', new TokenSet('expired', 'old-refresh', self::NOW - 1, true));
        $fake->transport->on(self::REFRESH, Response::json(['access_token' => 'new-access', 'refresh_token' => 'rotated-refresh', 'expires_in' => 7200]));
        $auth = $fake->client()->auth();

        $token = $auth->token('personal', true);

        $this->assertSame('new-access', $token->accessToken);
        $this->assertSame(self::NOW + 7200, $token->expiresAt);
        $this->assertTrue($token->authenticated);
        $this->assertSame('rotated-refresh', $fake->tokens->get('personal')?->refreshToken);
        $this->assertSame('old-refresh', FakeTransport::body($fake->transport->requests()[0])['refreshToken']);
        $this->assertSame('new-access', $auth->token('personal', true)->accessToken);
        $this->assertCount(1, $fake->transport->requests());
    }

    public function test_tokens_close_to_expiry_are_refreshed(): void
    {
        $fake = new FakeAlbertHeijn(self::NOW);
        $fake->tokens->put('personal', new TokenSet('almost', 'r', self::NOW + 60, true));
        $fake->transport->on(self::REFRESH, Response::json(['access_token' => 'fresh', 'expires_in' => 7200]));

        $this->assertSame('fresh', $fake->client()->auth()->token('personal')->accessToken);
        $this->assertSame('r', $fake->tokens->get('personal')?->refreshToken);
    }

    public function test_failed_refresh_neither_downgrades_to_anonymous_nor_deletes_credentials_nor_leaks_the_body(): void
    {
        $fake = new FakeAlbertHeijn(self::NOW);
        $fake->tokens->put('personal', new TokenSet('expired', 'old-refresh', 1, true));
        $fake->transport->on(self::REFRESH, Response::json(['secret' => 'should-not-be-in-errors'], 401));

        $error = $this->assertAhError(Reason::Authentication, static fn (): TokenSet => $fake->client()->auth()->token('personal', true));

        $this->assertStringNotContainsString('should-not-be-in-errors', (string) $error);
        $this->assertStringNotContainsString('old-refresh', (string) $error);
        $this->assertSame('old-refresh', $fake->tokens->get('personal')?->refreshToken);
        $this->assertCount(1, $fake->transport->requests());
    }

    public function test_member_profiles_need_an_authenticated_token_and_a_refresh_token_to_renew(): void
    {
        $fake = new FakeAlbertHeijn(self::NOW);
        $auth = $fake->client()->auth();

        $error = $this->assertAhError(Reason::Authentication, static fn (): TokenSet => $auth->token('missing'));
        $this->assertStringStartsWith('This AH profile is not connected', $error->getMessage());

        $fake->tokens->put('anon-like', new TokenSet('a', null, self::NOW + 7200, false));
        $this->assertAhError(Reason::Authentication, static fn (): TokenSet => $auth->token('anon-like'));

        $fake->tokens->put('stuck', new TokenSet('a', null, 0, true));
        $error = $this->assertAhError(Reason::Authentication, static fn (): TokenSet => $auth->token('stuck'));
        $this->assertSame('AH credentials expired. Reconnect this profile.', $error->getMessage());

        $error = $this->assertAhError(Reason::Authentication, static fn (): TokenSet => $auth->token('anonymous', true));
        $this->assertSame('Connect an AH account and select its profile for this operation.', $error->getMessage());
        $this->assertSame([], $fake->transport->requests());
    }

    public function test_the_anonymous_token_is_fetched_once_and_reused_until_it_expires(): void
    {
        $fake = new FakeAlbertHeijn(self::NOW);
        $fake->tokens->forget('anonymous');
        $fake->transport->on(self::ANONYMOUS, Response::json(['access_token' => 'anon-1', 'expires_in' => 7200]), Response::json(['access_token' => 'anon-2', 'expires_in' => 7200]));
        $auth = $fake->client()->auth();

        $this->assertSame('anon-1', $auth->token('anonymous')->accessToken);
        $this->assertSame('anon-1', $auth->token('anonymous')->accessToken);
        $this->assertFalse($fake->tokens->get('anonymous')->authenticated ?? true);
        $this->assertSame(['clientId' => 'appie-ios'], FakeTransport::body($fake->transport->requests()[0]));

        $fake->clock->setNow(self::NOW + 7200);
        $this->assertSame('anon-2', $auth->token('anonymous')->accessToken);
        $this->assertCount(2, $fake->transport->requests());
    }

    public function test_a_rejected_token_forces_a_new_one_even_when_it_has_not_expired(): void
    {
        $fake = new FakeAlbertHeijn(self::NOW);
        $fake->transport->on(self::ANONYMOUS, Response::json(['access_token' => 'fresh', 'expires_in' => 7200]));
        $auth = $fake->client()->auth();

        $this->assertSame('fake-anonymous-token', $auth->token('anonymous', false, 'other-token')->accessToken);
        $this->assertSame('fresh', $auth->token('anonymous', false, 'fake-anonymous-token')->accessToken);
    }

    public function test_late_rejection_does_not_expire_a_newer_token_but_a_matching_one_is_expired(): void
    {
        $fake = (new FakeAlbertHeijn(self::NOW))->connect('personal', 'new');
        $auth = $fake->client()->auth();

        $auth->invalidate('personal', 'old');
        $this->assertTrue($fake->tokens->get('personal')?->usable(self::NOW) ?? false);

        $auth->invalidate('personal', 'new');
        $this->assertSame(0, $fake->tokens->get('personal')?->expiresAt);
        $this->assertSame('fake-refresh-token', $fake->tokens->get('personal')->refreshToken ?? null);

        $auth->invalidate('nobody', 'x');
        $this->assertNull($fake->tokens->get('nobody'));
    }

    public function test_malformed_token_responses_are_invalid_responses_and_store_nothing(): void
    {
        $fake = new FakeAlbertHeijn(self::NOW);
        $fake->transport->on(self::TOKEN, Response::json(['access_token' => null]), new Response(200, 'not json'));
        $auth = $fake->client()->auth();

        $this->assertAhError(Reason::InvalidResponse, static fn () => $auth->login('personal', 'code'));
        $this->assertAhError(Reason::InvalidResponse, static fn () => $auth->login('personal', 'code'));
        $this->assertNull($fake->tokens->get('personal'));
    }

    public function test_stores_with_a_locker_are_locked_around_every_token_operation(): void
    {
        $events = [];
        $store = new class($events) implements LockerInterface, TokenStoreInterface
        {
            /** @var array<string, TokenSet> */
            private array $tokens = [];

            /** @param list<string> $events */
            public function __construct(private array &$events) {}

            public function lock(string $profile): callable
            {
                $this->events[] = 'lock:'.$profile;

                return function () use ($profile): void {
                    $this->events[] = 'release:'.$profile;
                };
            }

            public function get(string $profile): ?TokenSet
            {
                $this->events[] = 'get';

                return $this->tokens[$profile] ?? null;
            }

            public function put(string $profile, TokenSet $token): void
            {
                $this->events[] = 'put';
                $this->tokens[$profile] = $token;
            }

            public function forget(string $profile): void
            {
                $this->events[] = 'forget';
                unset($this->tokens[$profile]);
            }
        };
        $store->put('personal', TokenSetFactory::make(expiresAt: self::NOW + 7200));
        $events = [];
        $auth = $this->authWithStore($store);

        $auth->token('personal');
        $auth->logout('personal');

        $this->assertSame(['lock:personal', 'get', 'release:personal', 'lock:personal', 'forget', 'release:personal'], $events);
    }

    public function test_the_lock_is_released_when_the_operation_fails(): void
    {
        $released = 0;
        $store = new class($released) implements LockerInterface, TokenStoreInterface
        {
            public function __construct(private int &$released) {}

            public function lock(string $profile): callable
            {
                return function (): void {
                    $this->released++;
                };
            }

            public function get(string $profile): ?TokenSet
            {
                return null;
            }

            public function put(string $profile, TokenSet $token): void {}

            public function forget(string $profile): void {}
        };
        $auth = $this->authWithStore($store);

        $this->assertAhError(Reason::Authentication, static fn (): TokenSet => $auth->token('personal'));

        $this->assertSame(1, $released);
    }

    public function test_reentrant_token_access_for_the_same_profile_fails_fast_with_token_busy(): void
    {
        $fake = new FakeAlbertHeijn(self::NOW);
        $fake->tokens->forget('anonymous');
        $client = $fake->client();
        $fake->transport->on(self::ANONYMOUS, function () use ($client): Response {
            $client->auth()->token('anonymous');

            return Response::json(['access_token' => 'x', 'expires_in' => 7200]);
        });

        $error = $this->assertAhError(Reason::TokenBusy, static fn (): TokenSet => $client->auth()->token('anonymous'));

        $this->assertSame('Another request is refreshing this AH profile. Try again shortly.', $error->getMessage());
        $this->assertNull($fake->tokens->get('anonymous'));
        $this->assertCount(1, $fake->transport->requests());
    }
}
