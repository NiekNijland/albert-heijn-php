<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Http;

use JsonException;
use NiekNijland\AlbertHeijn\Support\Json;

final readonly class Response
{
    /** @var array<string, string> */
    public array $headers;

    /**
     * @param  array<string, string>  $headers  Header names are lower-cased on construction.
     */
    public function __construct(
        public int $status,
        public string $body = '',
        array $headers = [],
    ) {
        $normalised = [];
        foreach ($headers as $name => $value) {
            $normalised[strtolower($name)] = $value;
        }

        $this->headers = $normalised;
    }

    /**
     * @param  array<array-key, mixed>|object  $payload
     * @param  array<string, string>  $headers
     */
    public static function json(array|object $payload, int $status = 200, array $headers = []): self
    {
        return new self($status, json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $headers);
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * Decodes the body; null when it is not valid JSON.
     */
    public function decoded(): mixed
    {
        try {
            return Json::decode($this->body);
        } catch (JsonException) {
            return null;
        }
    }
}
