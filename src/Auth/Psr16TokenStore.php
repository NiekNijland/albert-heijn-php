<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Auth;

use NiekNijland\AlbertHeijn\Config;
use NiekNijland\AlbertHeijn\Data\TokenSet;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Support\ProfileName;
use Psr\SimpleCache\CacheInterface;
use Psr\SimpleCache\InvalidArgumentException;

/**
 * Stores tokens as JSON strings in any PSR-16 cache, without expiry. Use a persistent cache, and encrypt the
 * values in a decorator when the cache is shared.
 */
final readonly class Psr16TokenStore implements TokenStoreInterface
{
    public function __construct(
        private CacheInterface $cache,
        private string $clientId = Config::DEFAULT_CLIENT_ID,
        private string $prefix = 'ah.tokens.',
    ) {}

    public function get(string $profile): ?TokenSet
    {
        try {
            $stored = $this->cache->get($this->key($profile));
        } catch (InvalidArgumentException) {
            throw new AhException(Reason::TokenStorage, 'Stored AH credentials cannot be read. Reconnect this profile.');
        }

        if ($stored === null) {
            return null;
        }

        if (! is_string($stored)) {
            throw new AhException(Reason::TokenStorage, 'Stored AH credentials cannot be read. Reconnect this profile.');
        }

        return TokenSerializer::decode($stored);
    }

    public function put(string $profile, TokenSet $token): void
    {
        try {
            $stored = $this->cache->set($this->key($profile), TokenSerializer::encode($token));
        } catch (InvalidArgumentException) {
            $stored = false;
        }

        if (! $stored) {
            throw new AhException(Reason::TokenStorage, 'AH credentials cannot be stored. Check the cache.');
        }
    }

    public function forget(string $profile): void
    {
        try {
            $this->cache->delete($this->key($profile));
        } catch (InvalidArgumentException) {
            throw new AhException(Reason::TokenStorage, 'AH credentials cannot be removed. Check the cache.');
        }
    }

    private function key(string $profile): string
    {
        ProfileName::assertValid($profile);

        return $this->prefix.TokenSerializer::key($this->clientId, $profile);
    }
}
