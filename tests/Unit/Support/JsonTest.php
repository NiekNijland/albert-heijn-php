<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Support;

use JsonException;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Support\Json;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use PHPUnit\Framework\TestCase;
use stdClass;

final class JsonTest extends TestCase
{
    use AhAssertions;

    public function test_decode_keeps_empty_objects_distinct_from_empty_lists(): void
    {
        $decoded = Json::decode('{"a":{},"b":[],"c":{"d":1}}');

        $this->assertIsArray($decoded);
        $this->assertInstanceOf(stdClass::class, $decoded['a']);
        $this->assertSame([], $decoded['b']);
        $this->assertSame(['d' => 1], $decoded['c']);
    }

    public function test_decode_keeps_objects_with_list_like_keys_as_objects(): void
    {
        $decoded = Json::decode('{"0":"a","1":"b"}');

        $this->assertInstanceOf(stdClass::class, $decoded);
        $this->assertSame('{"0":"a","1":"b"}', json_encode($decoded));
    }

    public function test_decode_rejects_invalid_json_and_too_deep_documents(): void
    {
        $this->expectException(JsonException::class);
        Json::decode('{broken');
    }

    public function test_decode_enforces_the_depth_limit(): void
    {
        $this->expectException(JsonException::class);
        Json::decode(str_repeat('[', 5).str_repeat(']', 5), 3);
    }

    public function test_object_accepts_objects_and_rejects_everything_else(): void
    {
        $this->assertSame(['a' => 1], Json::object(['a' => 1]));
        $this->assertSame([], Json::object([]));
        $this->assertSame([], Json::object(new stdClass));

        foreach ([[1, 2], 'text', 5, null, true] as $value) {
            $error = $this->assertAhError(Reason::InvalidResponse, static fn (): array => Json::object($value));
            $this->assertFalse($error->outcomeUnknown);
        }
    }

    public function test_object_can_mark_the_outcome_unknown(): void
    {
        $error = $this->assertAhError(Reason::InvalidResponse, static fn (): array => Json::object(null, outcomeUnknown: true));

        $this->assertTrue($error->outcomeUnknown);
    }

    public function test_objects_requires_a_list_of_objects(): void
    {
        $this->assertSame([['a' => 1]], Json::objects([['a' => 1]]));
        $this->assertSame([], Json::objects([]));

        foreach ([['a' => 1], [1], 'x', new stdClass] as $value) {
            $this->assertAhError(Reason::InvalidResponse, static fn (): array => Json::objects($value));
        }
    }

    public function test_scalars_are_type_checked(): void
    {
        $this->assertSame('x', Json::string('x'));
        $this->assertSame(5, Json::integer(5, 1));
        $this->assertTrue(Json::boolean(true));

        $this->assertAhError(Reason::InvalidResponse, static fn (): string => Json::string(1));
        $this->assertAhError(Reason::InvalidResponse, static fn (): int => Json::integer('1'));
        $this->assertAhError(Reason::InvalidResponse, static fn (): int => Json::integer(0, 1));
        $this->assertAhError(Reason::InvalidResponse, static fn (): bool => Json::boolean(1));
    }

    public function test_cents_round_euro_amounts_and_reject_invalid_numbers(): void
    {
        $this->assertNull(Json::cents(null));
        $this->assertSame(510, Json::cents(5.1));
        $this->assertSame(0, Json::cents(0));
        $this->assertSame(199, Json::cents(1.99));
        $this->assertSame(1000, Json::cents(10));

        foreach ([-0.01, '1.99', NAN, INF, true] as $value) {
            $this->assertAhError(Reason::InvalidResponse, static fn (): ?int => Json::cents($value));
        }
    }
}
