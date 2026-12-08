<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit;

use NiekNijland\AlbertHeijn\Tests\GoldenCases;
use PHPUnit\Framework\TestCase;

/**
 * The golden files are shared with the Go and Rust ports and must stay byte-identical. Regenerate them with
 * `composer golden` only for an intended change.
 */
final class GoldenTest extends TestCase
{
    public function test_every_golden_file_is_reproduced_byte_for_byte(): void
    {
        foreach (GoldenCases::all() as $name => $json) {
            $this->assertSame((string) file_get_contents(__DIR__.'/../../golden/'.$name), $json, $name);
        }
    }

    public function test_the_golden_set_is_complete_and_has_no_stray_files(): void
    {
        $this->assertSame(
            ['bonus-periods.json', 'bonus-promotions.json', 'page-result.json', 'product-category-page.json', 'product-detail.json', 'product-page.json', 'recipe-detail.json', 'recipe-search.json', 'recipe.json', 'search-suggestions.json', 'store-search.json', 'taxonomy-tree-6401.json'],
            array_values(array_diff(scandir(__DIR__.'/../../golden') ?: [], ['.', '..'])),
        );
    }

    public function test_golden_files_are_canonical_json(): void
    {
        foreach (array_keys(GoldenCases::all()) as $name) {
            $contents = (string) file_get_contents(__DIR__.'/../../golden/'.$name);

            $this->assertMatchesRegularExpression('/[}\]]\n\z/', $contents);
            $this->assertStringNotContainsString("\t", $contents);
            $this->assertStringNotContainsString('\\/', $contents);
            $this->assertStringNotContainsString('\\u', $contents);
        }
    }
}
