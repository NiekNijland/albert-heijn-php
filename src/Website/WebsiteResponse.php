<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Website;

final readonly class WebsiteResponse
{
    /**
     * @param  string  $redirectUrl  Absolute redirect target, empty when the response is not a redirect.
     * @param  string|null  $retryAfter  Raw Retry-After header value (seconds or HTTP date), if any.
     */
    public function __construct(
        public int $status,
        public string $body = '',
        public string $contentType = 'text/html; charset=utf-8',
        public string $redirectUrl = '',
        public ?string $retryAfter = null,
    ) {}
}
