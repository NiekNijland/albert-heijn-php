<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Support;

use JsonException;
use NiekNijland\AlbertHeijn\Exception\AhException;
use stdClass;

/**
 * Generic JSON values are PHP arrays in AH's original key order. A JSON object without members is kept as an empty
 * stdClass by decode(), so that it is not confused with an empty list and survives re-encoding as {}.
 */
final class Json
{
    /**
     * @param  int<1, max>  $depth
     *
     * @throws JsonException
     */
    public static function decode(string $json, int $depth = 512): mixed
    {
        return self::normalise(json_decode($json, false, $depth, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    public static function object(mixed $value, bool $outcomeUnknown = false): array
    {
        if ($value instanceof stdClass) {
            return get_object_vars($value);
        }

        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw AhException::malformed($outcomeUnknown);
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function objects(mixed $value, bool $outcomeUnknown = false): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw AhException::malformed($outcomeUnknown);
        }

        return array_map(static fn (mixed $item): array => self::object($item, $outcomeUnknown), $value);
    }

    public static function string(mixed $value): string
    {
        if (! is_string($value)) {
            throw AhException::malformed();
        }

        return $value;
    }

    public static function integer(mixed $value, int $minimum = 0): int
    {
        if (! is_int($value) || $value < $minimum) {
            throw AhException::malformed();
        }

        return $value;
    }

    public static function boolean(mixed $value): bool
    {
        if (! is_bool($value)) {
            throw AhException::malformed();
        }

        return $value;
    }

    public static function cents(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) || $value < 0) {
            throw AhException::malformed();
        }

        return (int) round($value * 100);
    }

    private static function normalise(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::normalise(...), $value);
        }

        if (! $value instanceof stdClass) {
            return $value;
        }

        $members = get_object_vars($value);

        if ($members === []) {
            return $value;
        }

        $normalised = [];
        foreach ($members as $key => $member) {
            $normalised[$key] = self::normalise($member);
        }

        if (! array_is_list($normalised)) {
            return $normalised;
        }

        // An object with keys "0", "1", ... would turn into a list; keep it an object.
        $object = new stdClass;
        foreach ($normalised as $key => $member) {
            $object->{(string) $key} = $member;
        }

        return $object;
    }
}
