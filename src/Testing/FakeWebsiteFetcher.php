<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Testing;

use Closure;
use LogicException;
use NiekNijland\AlbertHeijn\Http\ConnectionException;
use NiekNijland\AlbertHeijn\Website\WebsiteFetcherInterface;
use NiekNijland\AlbertHeijn\Website\WebsiteResponse;

/**
 * Scripted website fetcher that records every URL and cookie jar it was asked for.
 */
final class FakeWebsiteFetcher implements WebsiteFetcherInterface
{
    /** @var list<array{url: string, cookieJar: string}> */
    private array $calls = [];

    /** @var list<WebsiteResponse|ConnectionException|Closure(string): (WebsiteResponse|ConnectionException)> */
    private array $queue = [];

    /**
     * @param  WebsiteResponse|ConnectionException|Closure(string): (WebsiteResponse|ConnectionException)  ...$responses
     */
    public function queue(WebsiteResponse|ConnectionException|Closure ...$responses): self
    {
        foreach ($responses as $response) {
            $this->queue[] = $response;
        }

        return $this;
    }

    public function queueHtml(string $html, int $status = 200): self
    {
        return $this->queue(new WebsiteResponse($status, $html));
    }

    public function fetch(string $url, string $cookieJar): WebsiteResponse
    {
        $this->calls[] = ['url' => $url, 'cookieJar' => $cookieJar];

        $next = array_shift($this->queue);

        if ($next === null) {
            throw new LogicException('FakeWebsiteFetcher has no response for '.$url.'.');
        }

        if ($next instanceof Closure) {
            $next = $next($url);
        }

        if ($next instanceof ConnectionException) {
            throw $next;
        }

        return $next;
    }

    /**
     * @return list<array{url: string, cookieJar: string}>
     */
    public function calls(): array
    {
        return $this->calls;
    }

    /**
     * @return list<string>
     */
    public function urls(): array
    {
        return array_column($this->calls, 'url');
    }
}
