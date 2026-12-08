<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Website;

use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Http\ConnectionException;

interface WebsiteFetcherInterface
{
    /**
     * Fetches one URL without following redirects. The URL has already been validated by WebsiteClient.
     * $cookieJar is the path of a private file that is shared by all hops and retries of one page() call; fetchers
     * without cookie state may ignore it.
     *
     * @throws ConnectionException for failures worth retrying (DNS, connect, TLS, timeout)
     * @throws AhException for failures that are not
     */
    public function fetch(string $url, string $cookieJar): WebsiteResponse;
}
