<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Testing;

use NiekNijland\AlbertHeijn\Data\TokenSet;

final class TokenSetFactory
{
    public static function make(string $accessToken = 'fake-access-token', ?string $refreshToken = 'fake-refresh-token', int $expiresAt = 1_800_007_200, bool $authenticated = true): TokenSet
    {
        return new TokenSet($accessToken, $refreshToken, $expiresAt, $authenticated);
    }
}
