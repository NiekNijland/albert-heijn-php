<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Http;

use SensitiveParameter;

/**
 * One HTTP exchange. Headers and body may carry credentials, so debug output hides them.
 */
final readonly class Request
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public string $method,
        public string $url,
        #[SensitiveParameter] public array $headers = [],
        #[SensitiveParameter] public ?string $body = null,
        public int $timeout = 20,
        public int $connectTimeout = 5,
    ) {}

    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['method' => $this->method, 'url' => $this->url, 'headers' => '[redacted]', 'body' => '[redacted]'];
    }
}
