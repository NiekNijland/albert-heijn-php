<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Support;

use DateTimeImmutable;
use NiekNijland\AlbertHeijn\Exception\AhException;

/**
 * Validation of caller input. Every failure is an AhException with reason invalid_argument, raised before any I/O.
 */
final class Input
{
    public const int MAX_INT = 2_147_483_647;

    public static function id(int $id, string $what): int
    {
        if ($id < 1 || $id > self::MAX_INT) {
            throw AhException::invalidArgument($what.' must be a positive integer.');
        }

        return $id;
    }

    /**
     * A distinct list of positive integer IDs (at most $max), or invalid_argument.
     *
     * @param  array<array-key, mixed>  $ids
     * @return list<int>
     */
    public static function ids(array $ids, string $what, int $max): array
    {
        if ($ids === [] || count($ids) > $max || ! array_is_list($ids)) {
            throw AhException::invalidArgument('Supply a list of 1 to '.$max.' '.$what.'.');
        }

        foreach ($ids as $id) {
            if (! is_int($id) || $id < 1 || $id > self::MAX_INT) {
                throw AhException::invalidArgument($what.' must be positive integers.');
            }
        }

        return array_values(array_unique($ids));
    }

    public static function text(string $value, string $what, int $max = 200): string
    {
        if (mb_trim($value) === '' || mb_strlen($value) > $max) {
            throw AhException::invalidArgument($what.' must be 1 to '.$max.' characters.');
        }

        return $value;
    }

    /**
     * Normalises a Dutch postal code to "1012JS" (no space, upper case).
     */
    public static function postalCode(string $value): string
    {
        if (preg_match('/^[1-9][0-9]{3}\\s?[A-Za-z]{2}$/D', $value) !== 1) {
            throw AhException::invalidArgument('Supply a Dutch postal code such as 1012 JS.');
        }

        return strtoupper(str_replace(' ', '', $value));
    }

    public static function date(string $value, string $what): string
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw AhException::invalidArgument($what.' must be a valid YYYY-MM-DD date.');
        }

        return $value;
    }

    /**
     * An upper-case enum-style token such as NATIONAL or PRICE_LOW_HIGH.
     */
    public static function token(string $value, string $what): string
    {
        if (preg_match('/^[A-Z][A-Z0-9_]{0,49}$/D', $value) !== 1) {
            throw AhException::invalidArgument($what.' must be an upper-case token such as NATIONAL.');
        }

        return $value;
    }

    /**
     * @param  list<string>  $allowed
     */
    public static function oneOf(string $value, array $allowed, string $what): string
    {
        if (! in_array($value, $allowed, true)) {
            throw AhException::invalidArgument($what.' must be one of '.implode(', ', $allowed).'.');
        }

        return $value;
    }

    public static function range(int $value, int $min, int $max, string $what): int
    {
        if ($value < $min || $value > $max) {
            throw AhException::invalidArgument($what.' must be between '.$min.' and '.$max.'.');
        }

        return $value;
    }
}
