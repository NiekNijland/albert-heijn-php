---
title: Installation and setup
weight: 2
---

Requires PHP 8.4+ with `ext-dom`, `ext-json` and `ext-mbstring`. The package is installed from GitHub:

```bash
composer config repositories.albert-heijn-php vcs https://github.com/nieknijland/albert-heijn-php
composer require nieknijland/albert-heijn-php:^0.1
```

Dependencies: `guzzlehttp/guzzle` for HTTP and `psr/simple-cache` for the optional PSR-16 token store.

## Building a client

```php
use NiekNijland\AlbertHeijn\AlbertHeijn;
use NiekNijland\AlbertHeijn\Config;

$ah = new AlbertHeijn(new Config(
    clientId: 'appie-ios',
    userAgent: 'Appie/9.28',
    timeout: 20,
    connectTimeout: 5,
    readAttempts: 2,
));
```

| Option | Default | Meaning |
|---|---|---|
| `clientId` | `appie-ios` | OAuth client id of the AH app |
| `userAgent` | `Appie/9.28` | `User-Agent` of API requests |
| `timeout` | `20` | Seconds for a whole request (API and website) |
| `connectTimeout` | `5` | Seconds to connect |
| `readAttempts` | `2` | Attempts for reads, clamped to 1-3. Writes always get one |
| `baseUrl` | `https://api.ah.nl` | API base URL (for tests and proxies); http or https, no credentials |
| `curlBinary` | `curl-impersonate` | Executable used for website pages |
| `browserProfile` | `chrome142` | Passed as `--impersonate` |
| `proxy` | `null` | Proxy URL for website requests only |
| `transport` | `GuzzleTransport` | `TransportInterface` for API requests |
| `websiteFetcher` | `CurlImpersonateFetcher` | `WebsiteFetcherInterface` for website pages |
| `tokenStore` | `InMemoryTokenStore` | `TokenStoreInterface` |
| `clock` | `SystemClock` | `ClockInterface` (time and sleeping) |

Invalid values fail at construction with `AhException` reason `configuration`.

## HTTP transport

`GuzzleTransport` wraps any Guzzle client (redirects and HTTP errors are always disabled, the SDK handles both):

```php
use GuzzleHttp\Client;
use NiekNijland\AlbertHeijn\Http\GuzzleTransport;

new Config(transport: new GuzzleTransport(new Client(['proxy' => 'http://proxy:3128'])));
```

Implement `TransportInterface::send(Request): Response` for another client (for example PSR-18). It must perform exactly one exchange, not follow redirects or retry, return error statuses as responses, and throw `ConnectionException` (without URLs or secrets in the message) when no response arrived.

## Token stores

| Store | Use |
|---|---|
| `InMemoryTokenStore` | Default. Tokens live as long as the process |
| `FileTokenStore($directory, $clientId)` | One JSON file per profile, named `sha256("clientId:profile").json`. The directory is created `0700`, files are `0600` and replaced atomically (temp file and rename) |
| `Psr16TokenStore($cache, $clientId, $prefix)` | Any persistent PSR-16 cache; values are JSON strings stored without expiry |

```php
use NiekNijland\AlbertHeijn\Auth\FileTokenStore;

$ah = new AlbertHeijn(new Config(tokenStore: new FileTokenStore(__DIR__.'/var/ah-tokens')));
```

Pass the same `clientId` to the store and to `Config`. A corrupt value fails with reason `token_storage`.

### Encrypting tokens

Encryption at rest is the consumer's job; the SDK never logs or prints tokens. A decorator keeps secrets out of the underlying store:

```php
use NiekNijland\AlbertHeijn\Auth\TokenStoreInterface;
use NiekNijland\AlbertHeijn\Data\TokenSet;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Exception\Reason;

final readonly class EncryptingTokenStore implements TokenStoreInterface
{
    public function __construct(private TokenStoreInterface $inner, private string $key) {} // 32 random bytes

    public function get(string $profile): ?TokenSet
    {
        $token = $this->inner->get($profile);

        return $token === null ? null : new TokenSet(
            $this->open($token->accessToken),
            $token->refreshToken === null ? null : $this->open($token->refreshToken),
            $token->expiresAt,
            $token->authenticated,
        );
    }

    public function put(string $profile, TokenSet $token): void
    {
        $this->inner->put($profile, new TokenSet(
            $this->seal($token->accessToken),
            $token->refreshToken === null ? null : $this->seal($token->refreshToken),
            $token->expiresAt,
            $token->authenticated,
        ));
    }

    public function forget(string $profile): void
    {
        $this->inner->forget($profile);
    }

    private function seal(string $secret): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce.sodium_crypto_secretbox($secret, $nonce, $this->key));
    }

    private function open(string $sealed): string
    {
        $raw = base64_decode($sealed, true);
        $plain = $raw === false ? false : sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $this->key);

        return $plain === false ? throw new AhException(Reason::TokenStorage, 'Stored AH credentials cannot be decrypted. Reconnect this profile.') : $plain;
    }
}
```

Keep the key outside the repository and the token directory. Losing the key requires reconnecting every profile.

### Sharing a store between processes

Refresh tokens rotate: every refresh invalidates the previous one. Exactly one process must own a profile's refresh token. If several processes share a store anyway, implement the optional `LockerInterface` on it: `lock($profile)` returns a release callback, and the SDK holds it around every token acquisition, refresh, invalidation and logout of that profile. Cross-process locking is otherwise out of scope.

## Website pages (`curl-impersonate`)

`website()` fetches pages with [curl-impersonate](https://github.com/lwthiker/curl-impersonate) because AH's website rejects plain HTTP clients. Install a build and point `curlBinary` at it. The curl configuration (URL, timeouts, cookie jar, proxy credentials) is sent on stdin (`--config -`), never in the argument list, and proxy environment variables are cleared for the child process.

This part is best effort: AH currently answers 403 ("access denied") to most website requests, in which case the call fails with reason `access_denied`. Recipes and categories use the mobile API and need no curl-impersonate. Provide your own `WebsiteFetcherInterface` if you have another way to fetch pages.
