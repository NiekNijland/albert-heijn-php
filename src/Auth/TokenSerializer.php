<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Auth;

use JsonException;
use NiekNijland\AlbertHeijn\Data\TokenSet;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Support\Json;

/**
 * Storage format shared by the built-in stores. Encrypt the result in a decorator if the store is not private.
 */
final class TokenSerializer
{
    public static function encode(TokenSet $token): string
    {
        return json_encode([
            'access_token' => $token->accessToken,
            'refresh_token' => $token->refreshToken,
            'expires_at' => $token->expiresAt,
            'authenticated' => $token->authenticated,
        ], JSON_THROW_ON_ERROR);
    }

    public static function decode(string $stored): TokenSet
    {
        try {
            $data = Json::object(Json::decode($stored));

            return new TokenSet(
                Json::string($data['access_token'] ?? null),
                isset($data['refresh_token']) ? Json::string($data['refresh_token']) : null,
                Json::integer($data['expires_at'] ?? null),
                Json::boolean($data['authenticated'] ?? null),
            );
        } catch (JsonException|AhException) {
            throw new AhException(Reason::TokenStorage, 'Stored AH credentials cannot be read. Reconnect this profile.');
        }
    }

    public static function key(string $clientId, string $profile): string
    {
        return hash('sha256', $clientId.':'.$profile);
    }
}
