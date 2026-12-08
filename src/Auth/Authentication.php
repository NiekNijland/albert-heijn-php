<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Auth;

use Closure;
use NiekNijland\AlbertHeijn\Data\TokenSet;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Http\ApiTransport;
use NiekNijland\AlbertHeijn\Support\ClockInterface;
use NiekNijland\AlbertHeijn\Support\Json;
use NiekNijland\AlbertHeijn\Support\KeyedLock;
use NiekNijland\AlbertHeijn\Support\ProfileName;
use SensitiveParameter;

final readonly class Authentication
{
    private KeyedLock $lock;

    public function __construct(
        private TokenStoreInterface $store,
        private ApiTransport $transport,
        private ClockInterface $clock,
        private string $clientId,
    ) {
        $this->lock = new KeyedLock;
    }

    public function loginUrl(): string
    {
        return 'https://login.ah.nl/login?'.http_build_query([
            'client_id' => $this->clientId,
            'response_type' => 'code',
            'redirect_uri' => 'appie://login-exit',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Exchanges the one-time code from the appie://login-exit redirect (the value after "code=") for member tokens.
     */
    public function login(string $profile, #[SensitiveParameter] string $code): void
    {
        ProfileName::assertPersonal($profile);

        if (mb_trim($code) === '' || str_contains($code, '://')) {
            throw AhException::invalidArgument('Supply the one-time code value from the AH redirect, not the full URL.');
        }

        $this->locked($profile, function () use ($profile, $code): void {
            $token = TokenSet::fromResponse(Json::object($this->transport->send('POST', '/mobile-auth/v1/auth/token', [
                'clientId' => $this->clientId, 'code' => $code,
            ])), true, $this->clock->now());
            $this->store->put($profile, $token);
        });
    }

    public function importRefreshToken(string $profile, #[SensitiveParameter] string $refreshToken): void
    {
        ProfileName::assertPersonal($profile);

        if (mb_trim($refreshToken) === '') {
            throw AhException::invalidArgument('A refresh token is required.');
        }

        $this->locked($profile, function () use ($profile, $refreshToken): void {
            $this->store->put($profile, $this->refresh(new TokenSet('', $refreshToken, 0, true)));
        });
    }

    public function token(string $profile, bool $requireMember = false, #[SensitiveParameter] ?string $rejectedToken = null): TokenSet
    {
        ProfileName::assertValid($profile);

        if ($requireMember && $profile === ProfileName::ANONYMOUS) {
            throw new AhException(Reason::Authentication, 'Connect an AH account and select its profile for this operation.');
        }

        return $this->locked($profile, function () use ($profile, $rejectedToken): TokenSet {
            $token = $this->store->get($profile);

            if ($profile !== ProfileName::ANONYMOUS && (! $token instanceof TokenSet || ! $token->authenticated)) {
                throw new AhException(Reason::Authentication, 'This AH profile is not connected. Log in or import a refresh token first.');
            }

            if ($token instanceof TokenSet && $token->usable($this->clock->now()) && ($rejectedToken === null || $token->accessToken !== $rejectedToken)) {
                return $token;
            }

            if ($token instanceof TokenSet && $token->authenticated) {
                $token = $this->refresh($token);
            } else {
                $token = TokenSet::fromResponse(Json::object($this->transport->send('POST', '/mobile-auth/v1/auth/token/anonymous', ['clientId' => $this->clientId])), false, $this->clock->now());
            }

            $this->store->put($profile, $token);

            return $token;
        });
    }

    /**
     * Expires the stored token, but only when it still is the one the API rejected.
     */
    public function invalidate(string $profile, #[SensitiveParameter] string $rejectedToken): void
    {
        $this->locked($profile, function () use ($profile, $rejectedToken): void {
            $token = $this->store->get($profile);

            if ($token instanceof TokenSet && $token->accessToken === $rejectedToken) {
                $this->store->put($profile, $token->expired());
            }
        });
    }

    public function logout(string $profile): void
    {
        ProfileName::assertValid($profile);

        $this->locked($profile, function () use ($profile): void {
            $this->store->forget($profile);
        });
    }

    private function refresh(TokenSet $previous): TokenSet
    {
        if ($previous->refreshToken === null) {
            throw new AhException(Reason::Authentication, 'AH credentials expired. Reconnect this profile.');
        }

        return TokenSet::fromResponse(Json::object($this->transport->send('POST', '/mobile-auth/v1/auth/token/refresh', [
            'clientId' => $this->clientId, 'refreshToken' => $previous->refreshToken,
        ])), true, $this->clock->now(), $previous);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function locked(string $profile, Closure $callback): mixed
    {
        return $this->lock->run('token:'.$profile, function () use ($profile, $callback): mixed {
            $release = $this->store instanceof LockerInterface ? $this->store->lock($profile) : null;

            try {
                return $callback();
            } finally {
                if ($release !== null) {
                    $release();
                }
            }
        }, 'Another request is refreshing this AH profile. Try again shortly.');
    }
}
