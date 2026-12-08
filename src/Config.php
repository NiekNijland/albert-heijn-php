<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn;

use NiekNijland\AlbertHeijn\Auth\TokenStoreInterface;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Http\TransportInterface;
use NiekNijland\AlbertHeijn\Support\ClockInterface;
use NiekNijland\AlbertHeijn\Website\WebsiteFetcherInterface;

/**
 * Client configuration. Invalid values fail at construction with reason `configuration`.
 */
final readonly class Config
{
    public const string DEFAULT_CLIENT_ID = 'appie-ios';

    public const string DEFAULT_BASE_URL = 'https://api.ah.nl';

    /** Read attempts, clamped to 1-3. */
    public int $readAttempts;

    /** Base URL without a trailing slash. */
    public string $baseUrl;

    public function __construct(
        public string $clientId = self::DEFAULT_CLIENT_ID,
        public string $userAgent = 'Appie/9.28',
        public int $timeout = 20,
        public int $connectTimeout = 5,
        int $readAttempts = 2,
        string $baseUrl = self::DEFAULT_BASE_URL,
        public string $curlBinary = 'curl-impersonate',
        public string $browserProfile = 'chrome142',
        public ?string $proxy = null,
        public ?TransportInterface $transport = null,
        public ?WebsiteFetcherInterface $websiteFetcher = null,
        public ?TokenStoreInterface $tokenStore = null,
        public ?ClockInterface $clock = null,
    ) {
        if (preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $clientId) !== 1) {
            throw AhException::configuration('The client ID must contain 1–100 letters, digits, dots, underscores or hyphens.');
        }

        if ($userAgent === '' || $this->hasControlCharacters($userAgent)) {
            throw AhException::configuration('The user agent must be a non-empty single line.');
        }

        if ($timeout < 1 || $connectTimeout < 1) {
            throw AhException::configuration('Timeouts must be at least one second.');
        }

        if ($curlBinary === '' || $this->hasControlCharacters($curlBinary)) {
            throw AhException::configuration('The curl binary must be a non-empty path or command name.');
        }

        if (preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $browserProfile) !== 1) {
            throw AhException::configuration('The browser profile must contain 1–64 letters, digits, dots, underscores or hyphens.');
        }

        if ($proxy !== null && ($proxy === '' || $this->hasControlCharacters($proxy) || ! str_contains($proxy, '://'))) {
            throw AhException::configuration('The proxy must be a URL such as http://host:8000.');
        }

        $this->readAttempts = max(1, min(3, $readAttempts));
        $this->baseUrl = $this->normaliseBaseUrl($baseUrl);
    }

    private function normaliseBaseUrl(string $baseUrl): string
    {
        $parts = parse_url($baseUrl);

        if ($parts === false
            || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || ($parts['host'] ?? '') === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || $this->hasControlCharacters($baseUrl)
            || str_contains($baseUrl, ' ')) {
            throw AhException::configuration('The base URL must be an http(s) URL without credentials, query or fragment.');
        }

        return rtrim($baseUrl, '/');
    }

    private function hasControlCharacters(string $value): bool
    {
        return preg_match('/[\x00-\x1f\x7f]/', $value) === 1;
    }
}
