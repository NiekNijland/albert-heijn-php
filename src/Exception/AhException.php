<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Exception;

use RuntimeException;

/**
 * The single error type of the package. Messages never contain response bodies, headers, tokens or URLs with
 * secrets, and no previous exception is chained (HTTP client exceptions hold request bodies).
 */
final class AhException extends RuntimeException
{
    public function __construct(
        public readonly Reason $reason,
        string $message,
        public readonly ?int $status = null,
        public readonly ?int $retryAfter = null,
        public readonly bool $outcomeUnknown = false,
    ) {
        parent::__construct($message);
    }

    public static function malformed(bool $outcomeUnknown = false): self
    {
        return new self(Reason::InvalidResponse, 'AH returned an unexpected response shape. The upstream contract may have changed.', outcomeUnknown: $outcomeUnknown);
    }

    public static function invalidArgument(string $message): self
    {
        return new self(Reason::InvalidArgument, $message);
    }

    public static function configuration(string $message): self
    {
        return new self(Reason::Configuration, $message);
    }
}
