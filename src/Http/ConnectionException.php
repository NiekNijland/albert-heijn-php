<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Http;

use RuntimeException;

/**
 * The exchange could not be completed (DNS, connect, TLS, timeout, aborted). Raised by transports and website
 * fetchers; the SDK retries reads and converts it to an AhException. The message must not contain URLs or secrets.
 */
final class ConnectionException extends RuntimeException
{
    public function __construct(string $message = 'Connection failed.', public readonly ?int $exitCode = null)
    {
        parent::__construct($message);
    }
}
