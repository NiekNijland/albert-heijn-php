<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Http;

interface TransportInterface
{
    /**
     * Performs exactly one HTTP exchange. Must not follow redirects, retry or throw on HTTP error statuses.
     *
     * @throws ConnectionException when no response could be obtained
     */
    public function send(Request $request): Response;
}
