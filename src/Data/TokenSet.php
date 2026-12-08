<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Data;

use JsonSerializable;
use NiekNijland\AlbertHeijn\Support\Json;
use SensitiveParameter;

final readonly class TokenSet implements JsonSerializable
{
    public function __construct(
        #[SensitiveParameter] public string $accessToken,
        #[SensitiveParameter] public ?string $refreshToken,
        public int $expiresAt,
        public bool $authenticated,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromResponse(#[SensitiveParameter] array $data, bool $authenticated, int $now, ?self $previous = null): self
    {
        return new self(
            Json::string($data['access_token'] ?? null),
            isset($data['refresh_token']) ? Json::string($data['refresh_token']) : $previous?->refreshToken,
            $now + Json::integer($data['expires_in'] ?? null, 1),
            $authenticated,
        );
    }

    public function usable(int $now): bool
    {
        return $this->expiresAt > $now + 60;
    }

    public function expired(): self
    {
        return new self($this->accessToken, $this->refreshToken, 0, $this->authenticated);
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['accessToken' => '[redacted]', 'refreshToken' => '[redacted]', 'expiresAt' => $this->expiresAt, 'authenticated' => $this->authenticated];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return $this->__debugInfo();
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }
}
