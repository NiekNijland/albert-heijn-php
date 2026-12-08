<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Auth;

use NiekNijland\AlbertHeijn\Auth\FileTokenStore;
use NiekNijland\AlbertHeijn\Auth\TokenStoreInterface;
use NiekNijland\AlbertHeijn\Data\TokenSet;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Exception\Reason;
use PHPUnit\Framework\TestCase;

/**
 * Keeps the encryption decorator from docs/installation-and-setup.md working.
 */
final class EncryptingTokenStoreExampleTest extends TestCase
{
    public function test_the_documented_decorator_keeps_secrets_out_of_the_stored_file(): void
    {
        if (! function_exists('sodium_crypto_secretbox')) {
            $this->markTestSkipped('ext-sodium is not available.');
        }

        $directory = sys_get_temp_dir().'/ah-enc-'.bin2hex(random_bytes(6));
        $store = new EncryptingTokenStore(new FileTokenStore($directory), random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));

        try {
            $store->put('personal', new TokenSet('access-secret', 'refresh-secret', 99, true));

            $contents = (string) file_get_contents((string) glob($directory.'/*.json')[0]);
            $this->assertStringNotContainsString('access-secret', $contents);
            $this->assertStringNotContainsString('refresh-secret', $contents);
            $token = $store->get('personal');
            $this->assertSame(['access-secret', 'refresh-secret', 99, true], [$token?->accessToken, $token?->refreshToken, $token?->expiresAt, $token?->authenticated]);
            $this->assertNull($store->get('other'));
            $store->forget('personal');
            $this->assertNull($store->get('personal'));
        } finally {
            foreach (glob($directory.'/*') ?: [] as $file) {
                unlink($file);
            }
            @rmdir($directory);
        }
    }
}

final readonly class EncryptingTokenStore implements TokenStoreInterface
{
    public function __construct(private TokenStoreInterface $inner, private string $key) {}

    public function get(string $profile): ?TokenSet
    {
        $token = $this->inner->get($profile);

        return $token instanceof TokenSet ? new TokenSet(
            $this->open($token->accessToken),
            $token->refreshToken === null ? null : $this->open($token->refreshToken),
            $token->expiresAt,
            $token->authenticated,
        ) : null;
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
