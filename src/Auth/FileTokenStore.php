<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Auth;

use NiekNijland\AlbertHeijn\Config;
use NiekNijland\AlbertHeijn\Data\TokenSet;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Support\ProfileName;

/**
 * One JSON file per profile (directory 0700, files 0600, atomic replace). The file name is the sha256 of
 * "clientId:profile". Tokens are stored in plain text: protect the directory or wrap the store in an encrypting
 * decorator.
 */
final readonly class FileTokenStore implements TokenStoreInterface
{
    public function __construct(
        private string $directory,
        private string $clientId = Config::DEFAULT_CLIENT_ID,
    ) {}

    public function get(string $profile): ?TokenSet
    {
        $path = $this->path($profile);

        if (! is_file($path)) {
            return null;
        }

        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw new AhException(Reason::TokenStorage, 'Stored AH credentials cannot be read. Reconnect this profile.');
        }

        return TokenSerializer::decode($contents);
    }

    public function put(string $profile, TokenSet $token): void
    {
        $path = $this->path($profile);
        $this->ensureDirectory();

        $temporary = @tempnam($this->directory, '.ah-token-');

        if ($temporary === false) {
            throw new AhException(Reason::TokenStorage, 'AH credentials cannot be stored. Check the token directory permissions.');
        }

        try {
            @chmod($temporary, 0600);

            if (@file_put_contents($temporary, TokenSerializer::encode($token)) === false || ! @rename($temporary, $path)) {
                throw new AhException(Reason::TokenStorage, 'AH credentials cannot be stored. Check the token directory permissions.');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    public function forget(string $profile): void
    {
        $path = $this->path($profile);

        if (is_file($path) && ! @unlink($path)) {
            throw new AhException(Reason::TokenStorage, 'AH credentials cannot be removed. Check the token directory permissions.');
        }
    }

    private function path(string $profile): string
    {
        ProfileName::assertValid($profile);

        return rtrim($this->directory, '/\\').DIRECTORY_SEPARATOR.TokenSerializer::key($this->clientId, $profile).'.json';
    }

    private function ensureDirectory(): void
    {
        if (is_dir($this->directory)) {
            return;
        }

        if (! @mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
            throw new AhException(Reason::TokenStorage, 'AH credentials cannot be stored. Check the token directory permissions.');
        }
    }
}
