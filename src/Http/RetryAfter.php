<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Http;

use DateTimeImmutable;
use DateTimeZone;

final class RetryAfter
{
    /** RFC 7231 IMF-fixdate; the DATE_RFC7231 constant is deprecated since PHP 8.5. */
    private const string HTTP_DATE = 'D, d M Y H:i:s \G\M\T';

    /**
     * Seconds to wait, from a delay in seconds or an RFC 7231 HTTP date measured against $now (unix seconds).
     */
    public static function parse(string $header, int $now): ?int
    {
        if (ctype_digit($header)) {
            return (int) $header;
        }

        $date = DateTimeImmutable::createFromFormat('!'.self::HTTP_DATE, $header, new DateTimeZone('GMT'));

        if ($date === false || $date->format(self::HTTP_DATE) !== $header) {
            return null;
        }

        return max(0, $date->getTimestamp() - $now);
    }
}
