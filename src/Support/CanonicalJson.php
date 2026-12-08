<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Support;

use JsonException;

/**
 * Canonical JSON shared by all ports: keys in output order, 2-space indent, UTF-8, unescaped slashes and unicode
 * (including U+2028/U+2029), floats keep their zero fraction (100.0), trailing newline.
 */
final class CanonicalJson
{
    /**
     * @throws JsonException
     */
    public static function encode(mixed $value): string
    {
        $json = json_encode(
            $value,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
        );

        // PHP indents with four spaces. Strings never contain raw newlines, so only real indentation is touched.
        $json = preg_replace_callback(
            '/^ +/m',
            static fn (array $match): string => str_repeat(' ', intdiv(strlen($match[0]), 2)),
            $json,
        );

        return ($json ?? '')."\n";
    }
}
