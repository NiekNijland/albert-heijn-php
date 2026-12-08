<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Website;

use DOMDocument;
use DOMXPath;
use JsonException;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Support\Json;
use stdClass;

final class PageParser
{
    private const int JSON_DEPTH = 128;

    /**
     * Parses JSON and HTML as data. Never executes scripts from AH.
     *
     * @return array{title: string, categories: list<array<string, mixed>>, productIds: list<int>, recipes: list<array<string, mixed>>, links: list<string>}
     */
    public function parse(string $html): array
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);

        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $xpath = new DOMXPath($document);
        $title = mb_trim((string) $xpath->evaluate('string(//title)'));

        if ($title === '' || preg_match('/access denied|just a moment|captcha|robot/i', $title) === 1) {
            throw new AhException(Reason::AccessDenied, 'AH returned an access challenge instead of a catalogue page.');
        }

        $categories = [];
        $products = [];
        $recipes = [];
        $flight = '';

        foreach ($document->getElementsByTagName('script') as $script) {
            $text = $script->textContent;

            if ($script->getAttribute('type') === 'application/ld+json') {
                try {
                    $this->collect(Json::decode($text, self::JSON_DEPTH), $categories, $products, $recipes);
                } catch (JsonException) {
                    throw AhException::malformed();
                }
            }

            $scriptText = mb_rtrim(mb_trim($text), ';');
            $prefix = 'self.__next_f.push(';

            if (str_starts_with($scriptText, $prefix) && str_ends_with($scriptText, ')')) {
                try {
                    $chunk = Json::decode(mb_substr($scriptText, mb_strlen($prefix), -1), self::JSON_DEPTH);
                } catch (JsonException) {
                    throw AhException::malformed();
                }

                if (is_array($chunk) && ($chunk[0] ?? null) === 1 && is_string($chunk[1] ?? null)) {
                    $flight .= $chunk[1];
                }
            }
        }

        foreach (explode("\n", $flight) as $line) {
            if (preg_match('/^[a-f0-9]+:([\[{].*)$/s', $line, $match) !== 1) {
                continue;
            }

            try {
                $this->collect(Json::decode($match[1], self::JSON_DEPTH), $categories, $products, $recipes);
            } catch (JsonException) {
                // React Flight also contains non-JSON control records; only JSON records carry our catalogue data.
                continue;
            }
        }

        $links = [];

        foreach ($document->getElementsByTagName('a') as $link) {
            $href = $link->getAttribute('href');

            if (preg_match('~^/(?:producten|allerhande|bonus|winkels)(?:/|\?|$)~', $href) === 1) {
                $links[$href] = $href;
            }

            if (preg_match('~/producten/product/wi([0-9]+)~', $href, $match) === 1) {
                $products[(int) $match[1]] = (int) $match[1];
            }

            if (preg_match('~^/producten/([0-9]+)/([^/?]+)$~', $href, $match) === 1) {
                $id = (int) $match[1];
                $categories[$id] ??= ['id' => $id, 'name' => mb_trim($link->textContent), 'slug' => $match[2]];
            }
        }

        return [
            'title' => $title,
            'categories' => array_values($categories),
            'productIds' => array_values($products),
            'recipes' => $recipes,
            'links' => array_values($links),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $categories
     * @param  array<int, int>  $products
     * @param  list<array<string, mixed>>  $recipes
     */
    private function collect(mixed $value, array &$categories, array &$products, array &$recipes): void
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }

        if (! is_array($value)) {
            return;
        }

        if (in_array($value['__typename'] ?? null, ['ProductTaxonomy', 'SearchTaxonomy'], true) && is_int($value['id'] ?? null) && is_string($value['name'] ?? null)) {
            $categories[$value['id']] = array_intersect_key($value, array_flip(['id', 'name', 'slug', 'parents', 'children', 'totalProductCount', 'topLevelImage']));
        }

        if (($value['__typename'] ?? null) === 'Product' && is_int($value['id'] ?? null) && $value['id'] > 0) {
            $products[$value['id']] = $value['id'];
        }

        if (($value['@type'] ?? null) === 'Recipe') {
            $recipes[] = Json::object($value);
        }

        foreach ($value as $child) {
            if (is_array($child) || $child instanceof stdClass) {
                $this->collect($child, $categories, $products, $recipes);
            }
        }
    }
}
