<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Website;

use NiekNijland\AlbertHeijn\Config;
use NiekNijland\AlbertHeijn\Data\PageResult;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Http\ConnectionException;
use NiekNijland\AlbertHeijn\Http\RetryAfter;
use NiekNijland\AlbertHeijn\Support\ClockInterface;

final readonly class WebsiteClient
{
    private const string ORIGIN = 'https://www.ah.nl';

    private const int MAX_FETCHES = 4;

    public function __construct(
        private WebsiteFetcherInterface $fetcher,
        private PageParser $parser,
        private ClockInterface $clock,
        private Config $config,
    ) {}

    /**
     * Fetches one public page. Relative paths resolve against https://www.ah.nl. Every URL, including each redirect
     * target, must be a https://www.ah.nl page under /producten, /zoeken, /allerhande, /bonus or /winkels.
     */
    public function page(string $path = '/producten'): PageResult
    {
        $url = str_starts_with($path, '/') ? self::ORIGIN.$path : $path;
        $this->validateUrl($url);

        $cookieJar = tempnam(sys_get_temp_dir(), 'ah-public-');

        if ($cookieJar === false) {
            throw new AhException(Reason::Transport, 'Cannot create a temporary AH session.');
        }

        try {
            for ($fetch = 0; $fetch < self::MAX_FETCHES; $fetch++) {
                $this->validateUrl($url);
                $response = $this->fetch($url, $cookieJar);

                if ($response->status >= 300 && $response->status < 400 && $response->redirectUrl !== '') {
                    $url = $response->redirectUrl;

                    continue;
                }

                if ($response->status !== 200) {
                    throw new AhException(
                        $response->status === 429 ? Reason::RateLimited : Reason::AccessDenied,
                        'AH website request failed (HTTP '.$response->status.').',
                        $response->status,
                        $this->retryAfter($response),
                    );
                }

                if (! str_contains($response->contentType, 'text/html')) {
                    throw AhException::malformed();
                }

                $parsed = $this->parser->parse($response->body);

                return new PageResult($url, $parsed['title'], $parsed['categories'], $parsed['productIds'], $parsed['recipes'], $parsed['links']);
            }

            throw new AhException(Reason::Redirect, 'AH returned too many redirects.');
        } finally {
            @unlink($cookieJar);
        }
    }

    private function fetch(string $url, string $cookieJar): WebsiteResponse
    {
        $attempts = $this->config->readAttempts;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = $this->fetcher->fetch($url, $cookieJar);
            } catch (ConnectionException $exception) {
                if ($attempt < $attempts) {
                    $this->clock->sleepMilliseconds(250 * $attempt);

                    continue;
                }

                throw new AhException(
                    Reason::Transport,
                    $exception->exitCode !== null
                        ? 'curl-impersonate failed (exit '.$exception->exitCode.'). Verify the configured binary and browser profile.'
                        : 'Cannot reach the AH website. Check connectivity before trying again.',
                );
            }

            $retryAfter = $this->retryAfter($response);

            if (($response->status === 429 || $response->status >= 500) && $attempt < $attempts && ($retryAfter === null || $retryAfter <= 2)) {
                $this->clock->sleepMilliseconds(($retryAfter ?? 1) * 1000);

                continue;
            }

            return $response;
        }

        throw AhException::malformed();
    }

    private function retryAfter(WebsiteResponse $response): ?int
    {
        return $response->retryAfter === null ? null : RetryAfter::parse($response->retryAfter, $this->clock->now());
    }

    private function validateUrl(string $url): void
    {
        $parts = parse_url($url);

        if ($parts === false
            || ($parts['scheme'] ?? '') !== 'https'
            || ($parts['host'] ?? '') !== 'www.ah.nl'
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['port'])
            || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            throw AhException::invalidArgument('Only public HTTPS pages on www.ah.nl are allowed.');
        }

        $path = $parts['path'] ?? '/';

        if ($path !== '/' && preg_match('~^/(producten|zoeken|allerhande|bonus|winkels)(/|$)~', $path) !== 1) {
            throw AhException::invalidArgument('Use a public AH catalogue, recipe, Bonus, or store page.');
        }
    }
}
