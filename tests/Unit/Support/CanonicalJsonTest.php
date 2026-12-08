<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Support;

use NiekNijland\AlbertHeijn\Support\CanonicalJson;
use NiekNijland\AlbertHeijn\Support\Json;
use NiekNijland\AlbertHeijn\Tests\GoldenCases;
use PHPUnit\Framework\TestCase;

final class CanonicalJsonTest extends TestCase
{
    public function test_output_uses_two_space_indent_unescaped_slashes_and_unicode_and_a_trailing_newline(): void
    {
        $json = CanonicalJson::encode(['url' => 'https://www.ah.nl/a', 'name' => 'crème fraîche', 'list' => [1, 2], 'empty' => [], 'nested' => ['a' => null]]);

        $this->assertSame(<<<'JSON'
        {
          "url": "https://www.ah.nl/a",
          "name": "crème fraîche",
          "list": [
            1,
            2
          ],
          "empty": [],
          "nested": {
            "a": null
          }
        }

        JSON, $json);
    }

    public function test_indentation_like_text_inside_strings_is_untouched(): void
    {
        $json = CanonicalJson::encode(['text' => "line\n        indented"]);

        $this->assertSame("{\n  \"text\": \"line\\n        indented\"\n}\n", $json);
    }

    public function test_float_zero_fractions_and_empty_objects_survive_a_round_trip(): void
    {
        $source = GoldenCases::fixture('detail.json');

        $this->assertSame($source, CanonicalJson::encode(Json::decode($source)));
    }

    public function test_all_fixtures_round_trip_byte_for_byte(): void
    {
        $names = ['search.json', 'category.json', 'bonus.json', 'recipe.json'];

        foreach (glob(__DIR__.'/../../Fixtures/ah-2026-12/*.json') ?: [] as $path) {
            $names[] = 'ah-2026-12/'.basename($path);
        }

        foreach ($names as $name) {
            $source = GoldenCases::fixture($name);

            $this->assertSame($source, CanonicalJson::encode(Json::decode($source)), $name);
        }
    }
}
