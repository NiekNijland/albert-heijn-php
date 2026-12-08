<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Auth;

use NiekNijland\AlbertHeijn\Data\TokenSet;

final class InMemoryTokenStore implements TokenStoreInterface
{
    /** @var array<string, TokenSet> */
    private array $tokens = [];

    public function get(string $profile): ?TokenSet
    {
        return $this->tokens[$profile] ?? null;
    }

    public function put(string $profile, TokenSet $token): void
    {
        $this->tokens[$profile] = $token;
    }

    public function forget(string $profile): void
    {
        unset($this->tokens[$profile]);
    }
}
