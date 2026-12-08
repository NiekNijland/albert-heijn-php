<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Auth;

use DateInterval;
use NiekNijland\AlbertHeijn\Auth\FileTokenStore;
use NiekNijland\AlbertHeijn\Auth\InMemoryTokenStore;
use NiekNijland\AlbertHeijn\Auth\Psr16TokenStore;
use NiekNijland\AlbertHeijn\Auth\TokenSerializer;
use NiekNijland\AlbertHeijn\Auth\TokenStoreInterface;
use NiekNijland\AlbertHeijn\Data\TokenSet;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use NiekNijland\AlbertHeijn\Tests\ArrayCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use Psr\SimpleCache\InvalidArgumentException;

final class TokenStoreTest extends TestCase
{
    use AhAssertions;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/ah-tokens-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    /**
     * @return iterable<string, array{0: callable(): TokenStoreInterface}>
     */
    public static function stores(): iterable
    {
        yield 'memory' => [static fn (): TokenStoreInterface => new InMemoryTokenStore];
        yield 'file' => [fn (): TokenStoreInterface => new FileTokenStore(sys_get_temp_dir().'/ah-tokens-shared-'.getmypid())];
        yield 'psr16' => [static fn (): TokenStoreInterface => new Psr16TokenStore(new ArrayCache)];
    }

    /**
     * @param  callable(): TokenStoreInterface  $make
     *
     * @dataProvider stores
     */
    #[DataProvider('stores')]
    public function test_every_store_isolates_profiles_and_round_trips_tokens(callable $make): void
    {
        $store = $make();
        $store->forget('alice');
        $store->forget('bob');

        $this->assertNull($store->get('alice'));

        $store->put('alice', new TokenSet('alice-secret', 'alice-refresh', 1000, true));
        $store->put('bob', new TokenSet('bob-secret', null, 2000, false));

        $alice = $store->get('alice');
        $bob = $store->get('bob');
        $this->assertInstanceOf(TokenSet::class, $alice);
        $this->assertInstanceOf(TokenSet::class, $bob);
        $this->assertSame(['alice-secret', 'alice-refresh', 1000, true], [$alice->accessToken, $alice->refreshToken, $alice->expiresAt, $alice->authenticated]);
        $this->assertSame('bob-secret', $bob->accessToken);
        $this->assertNull($bob->refreshToken);
        $this->assertFalse($bob->authenticated);
        $this->assertNull($store->get('anonymous'));

        $store->put('alice', new TokenSet('replaced', null, 5, true));
        $this->assertSame('replaced', $store->get('alice')?->accessToken);

        $store->forget('alice');
        $store->forget('alice');
        $this->assertNull($store->get('alice'));
        $this->assertSame('bob-secret', $store->get('bob')?->accessToken);

        $store->forget('bob');
        @rmdir(sys_get_temp_dir().'/ah-tokens-shared-'.getmypid());
    }

    public function test_file_store_uses_the_sha256_of_client_and_profile_with_private_permissions(): void
    {
        $store = new FileTokenStore($this->directory, 'my-client');

        $store->put('personal', new TokenSet('secret', 'refresh', 9, true));

        $expected = $this->directory.'/'.hash('sha256', 'my-client:personal').'.json';
        $this->assertFileExists($expected);
        $this->assertSame([basename($expected)], array_values(array_diff(scandir($this->directory) ?: [], ['.', '..'])), 'no temporary files may remain');

        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame('0700', substr(sprintf('%o', fileperms($this->directory)), -4));
            $this->assertSame('0600', substr(sprintf('%o', fileperms($expected)), -4));
        }

        $this->assertNull((new FileTokenStore($this->directory, 'another-client'))->get('personal'));
    }

    public function test_file_store_rejects_invalid_profile_names_and_corrupt_files(): void
    {
        $store = new FileTokenStore($this->directory);

        $this->assertAhError(Reason::InvalidArgument, static fn (): ?TokenSet => $store->get('../evil'));
        $this->assertAhError(Reason::InvalidArgument, static fn () => $store->put('a b', new TokenSet('a', null, 1, true)));

        $store->put('personal', new TokenSet('a', null, 1, true));
        file_put_contents($this->directory.'/'.hash('sha256', 'appie-ios:personal').'.json', '{not json');

        $error = $this->assertAhError(Reason::TokenStorage, static fn (): ?TokenSet => $store->get('personal'));
        $this->assertSame('Stored AH credentials cannot be read. Reconnect this profile.', $error->getMessage());
    }

    public function test_file_store_fails_with_token_storage_when_the_location_is_unusable(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ah-not-a-dir');
        $this->assertIsString($file);

        try {
            $this->assertAhError(Reason::TokenStorage, static fn () => (new FileTokenStore($file.'/sub'))->put('personal', new TokenSet('a', null, 1, true)));
        } finally {
            unlink($file);
        }
    }

    public function test_serializer_round_trips_and_rejects_malformed_values(): void
    {
        $token = new TokenSet('a', 'r', 5, true);

        $this->assertEquals($token, TokenSerializer::decode(TokenSerializer::encode($token)));
        $this->assertSame(hash('sha256', 'c:p'), TokenSerializer::key('c', 'p'));

        foreach (['', '[]', '{}', '{"access_token":1}', '{"access_token":"a","expires_at":"5","authenticated":true}', '{"access_token":"a","expires_at":5,"authenticated":"yes"}', 'null'] as $stored) {
            $this->assertAhError(Reason::TokenStorage, static fn (): TokenSet => TokenSerializer::decode($stored));
        }
    }

    public function test_psr16_store_keeps_json_without_expiry_under_a_prefixed_hashed_key(): void
    {
        $cache = new ArrayCache;
        $store = new Psr16TokenStore($cache, 'client', 'custom.');

        $store->put('personal', new TokenSet('secret', null, 7, true));

        $stored = $cache->get('custom.'.hash('sha256', 'client:personal'));
        $this->assertIsString($stored);
        $this->assertSame(7, json_decode($stored, true)['expires_at']);
    }

    public function test_psr16_store_reports_cache_failures_as_token_storage(): void
    {
        $failing = new Psr16TokenStore(new class extends ArrayCache
        {
            public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
            {
                return false;
            }
        });
        $this->assertAhError(Reason::TokenStorage, static fn () => $failing->put('personal', new TokenSet('a', null, 1, true)));

        $cache = new ArrayCache;
        $cache->set('ah.tokens.'.hash('sha256', 'appie-ios:personal'), ['not' => 'a string']);
        $this->assertAhError(Reason::TokenStorage, static fn (): ?TokenSet => (new Psr16TokenStore($cache))->get('personal'));

        $throwing = new Psr16TokenStore($this->throwingCache());
        $this->assertAhError(Reason::TokenStorage, static fn (): ?TokenSet => $throwing->get('personal'));
        $this->assertAhError(Reason::TokenStorage, static fn () => $throwing->put('personal', new TokenSet('a', null, 1, true)));
        $this->assertAhError(Reason::TokenStorage, static fn () => $throwing->forget('personal'));
        $this->assertAhError(Reason::InvalidArgument, static fn (): ?TokenSet => $throwing->get('bad name'));
    }

    private function throwingCache(): CacheInterface
    {
        $exception = new class extends \InvalidArgumentException implements InvalidArgumentException {};

        return new class($exception) extends ArrayCache
        {
            public function __construct(private readonly InvalidArgumentException $exception) {}

            public function get(string $key, mixed $default = null): mixed
            {
                throw $this->exception;
            }

            public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
            {
                throw $this->exception;
            }

            public function delete(string $key): bool
            {
                throw $this->exception;
            }
        };
    }
}
