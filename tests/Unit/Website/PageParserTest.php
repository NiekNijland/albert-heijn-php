<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Website;

use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use NiekNijland\AlbertHeijn\Tests\GoldenCases;
use NiekNijland\AlbertHeijn\Website\PageParser;
use PHPUnit\Framework\TestCase;

final class PageParserTest extends TestCase
{
    use AhAssertions;

    /**
     * @return array{title: string, categories: list<array<string, mixed>>, productIds: list<int>, recipes: list<array<string, mixed>>, links: list<string>}
     */
    private function parse(string $html): array
    {
        return (new PageParser)->parse($html);
    }

    private function flight(string ...$chunks): string
    {
        $scripts = array_map(static fn (string $chunk): string => '<script>self.__next_f.push([1,'.json_encode($chunk, JSON_UNESCAPED_SLASHES).'])</script>', $chunks);

        return '<html><title>AH</title>'.implode('', $scripts).'</html>';
    }

    public function test_scrapes_categories_and_products_from_real_react_flight_data_without_a_dom(): void
    {
        $page = $this->parse(GoldenCases::fixture('category.html'));

        $this->assertContains(129400, $page['productIds']);
        $category = array_values(array_filter($page['categories'], static fn (array $category): bool => $category['id'] === 6401))[0];
        $this->assertSame('Groente, aardappelen', $category['name']);
        $this->assertContains(1789, $category['children']);
        $this->assertSame('Aardappel, groente, fruit bestellen | Albert Heijn', $page['title']);
    }

    public function test_challenge_pages_and_empty_titles_are_not_returned_as_empty_catalogues(): void
    {
        foreach (['<html><title>Access Denied</title></html>', '<html><title>Just a moment...</title></html>', '<html><title>Captcha required</title></html>', '<html><title>Are you a ROBOT?</title></html>', '<html><title>  </title></html>', '<html><body>no title</body></html>', ''] as $html) {
            $error = $this->assertAhError(Reason::AccessDenied, fn (): array => $this->parse($html));

            $this->assertSame('AH returned an access challenge instead of a catalogue page.', $error->getMessage());
        }
    }

    public function test_recipe_json_ld_is_parsed_as_data_including_graph_nesting(): void
    {
        $page = $this->parse('<html><title>AH Recipe</title><script type="application/ld+json">{"@graph":[{"@type":"Recipe","name":"Tomatensoep","recipeIngredient":["2 tomaten"],"extra":{}}]}</script></html>');

        $this->assertSame(['2 tomaten'], $page['recipes'][0]['recipeIngredient']);
        $this->assertSame('Tomatensoep', $page['recipes'][0]['name']);
        $this->assertSame('{"@type":"Recipe","name":"Tomatensoep","recipeIngredient":["2 tomaten"],"extra":{}}', json_encode($page['recipes'][0]));
    }

    public function test_scripts_are_never_executed_and_other_script_types_are_ignored(): void
    {
        $page = $this->parse('<html><title>AH</title><script>document.title="x"; {"@type":"Recipe"}</script><script type="application/json">{"@type":"Recipe"}</script></html>');

        $this->assertSame('AH', $page['title']);
        $this->assertSame([], $page['recipes']);
    }

    public function test_invalid_json_ld_and_invalid_flight_pushes_are_invalid_responses(): void
    {
        $this->assertAhError(Reason::InvalidResponse, fn (): array => $this->parse('<html><title>AH</title><script type="application/ld+json">{broken</script></html>'));
        $this->assertAhError(Reason::InvalidResponse, fn (): array => $this->parse('<html><title>AH</title><script type="application/ld+json"></script></html>'));
        $this->assertAhError(Reason::InvalidResponse, fn (): array => $this->parse('<html><title>AH</title><script>self.__next_f.push([1,"unterminated)</script></html>'));
    }

    public function test_flight_chunks_are_concatenated_and_non_json_lines_skipped(): void
    {
        $taxonomy = '{"__typename":"ProductTaxonomy","id":7,"name":"Fruit","slug":"fruit","children":[8],"junk":"dropped"}';
        $html = $this->flight("0:\"not json at all\"\n1:I[123,[\"chunk\"],\"default\"]\n2:", '['.$taxonomy.',{"__typename":"Product","id":42},{"__typename":"Product","id":0},{"__typename":"Product","id":"9"}]'."\n3:{broken\n");

        $page = $this->parse($html);

        $this->assertSame([['id' => 7, 'name' => 'Fruit', 'slug' => 'fruit', 'children' => [8]]], $page['categories']);
        $this->assertSame([42], $page['productIds']);
    }

    public function test_only_type_one_chunks_with_string_payloads_are_used(): void
    {
        $html = '<html><title>AH</title><script>self.__next_f.push([0])</script><script>self.__next_f.push([2,"0:{\"__typename\":\"Product\",\"id\":1}"]);</script><script>self.__next_f.push([1,"0:{\"__typename\":\"Product\",\"id\":2}"]);</script></html>';

        $this->assertSame([2], $this->parse($html)['productIds']);
    }

    public function test_taxonomy_nodes_need_an_integer_id_and_a_name_and_keep_first_position_with_the_last_value(): void
    {
        $nodes = '[{"__typename":"SearchTaxonomy","id":1,"name":"First"},{"__typename":"SearchTaxonomy","id":2,"name":"Second"},{"__typename":"SearchTaxonomy","id":1,"name":"First again"},{"__typename":"SearchTaxonomy","id":"3","name":"String id"},{"__typename":"Other","id":4,"name":"Other"},{"__typename":"ProductTaxonomy","id":5}]';

        $page = $this->parse($this->flight('0:'.$nodes));

        $this->assertSame([1, 2], array_column($page['categories'], 'id'));
        $this->assertSame(['First again', 'Second'], array_column($page['categories'], 'name'));
    }

    public function test_anchors_provide_links_product_ids_and_categories_with_first_writer_winning(): void
    {
        $html = '<html><title>AH</title>'
            .'<a href="/producten/6401/groente-aardappelen"> Groente </a>'
            .'<a href="/producten/6401/other-slug">Duplicate</a>'
            .'<a href="/producten/product/wi129400/avocado">Avocado</a>'
            .'<a href="/producten/product/wi129400/avocado">Again</a>'
            .'<a href="/allerhande/recept/R-R1/x">Recept</a>'
            .'<a href="/bonus?week=1">Bonus</a>'
            .'<a href="/winkels">Winkels</a>'
            .'<a href="/producten">Alle</a>'
            .'<a href="/productenextra">No</a>'
            .'<a href="https://www.ah.nl/producten">Absolute</a>'
            .'<a href="/inspiratie">No</a><a>No href</a></html>';

        $page = $this->parse($html);

        $this->assertSame(['/producten/6401/groente-aardappelen', '/producten/6401/other-slug', '/producten/product/wi129400/avocado', '/allerhande/recept/R-R1/x', '/bonus?week=1', '/winkels', '/producten'], $page['links']);
        $this->assertSame([129400], $page['productIds']);
        $this->assertSame([['id' => 6401, 'name' => 'Groente', 'slug' => 'groente-aardappelen']], $page['categories']);
    }

    public function test_flight_categories_come_before_anchor_categories_and_win_on_conflict(): void
    {
        $html = '<html><title>AH</title><script>self.__next_f.push([1,"0:{\"__typename\":\"SearchTaxonomy\",\"id\":9,\"name\":\"Flight\"}"])</script><a href="/producten/9/anchor">Anchor</a><a href="/producten/10/second">Second</a></html>';

        $page = $this->parse($html);

        $this->assertSame([9, 10], array_column($page['categories'], 'id'));
        $this->assertSame('Flight', $page['categories'][0]['name']);
    }

    public function test_html_entities_and_non_utf8_documents_do_not_break_parsing(): void
    {
        $page = $this->parse('<html><head><title>Caf&eacute; &amp; Bar</title></head><body><a href="/producten/5/x">Caf&eacute;</a></body></html>');

        $this->assertSame('Café & Bar', $page['title']);
        $this->assertSame('Café', $page['categories'][0]['name']);
    }
}
