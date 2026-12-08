<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Graphql;

use NiekNijland\AlbertHeijn\Graphql\Documents;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionClassConstant;

final class DocumentsTest extends TestCase
{
    public function test_every_document_is_a_balanced_read_only_query_whose_root_field_can_be_skipped(): void
    {
        $documents = (new ReflectionClass(Documents::class))->getConstants(ReflectionClassConstant::IS_PUBLIC);
        $this->assertCount(26, $documents);

        foreach ($documents as $name => $document) {
            $this->assertIsString($document, $name);
            $this->assertMatchesRegularExpression('/^query \w+(\([^)]*\))? \{/', $document, $name);
            $this->assertStringNotContainsString('mutation', $document, $name);
            $this->assertSame(substr_count($document, '{'), substr_count($document, '}'), $name);
            $this->assertSame(substr_count($document, '('), substr_count($document, ')'), $name);
            $this->assertSame(1, preg_match('/^((?:mutation|query)[^{]+\{\s*\w+(?:\([^)]*\))?)/', $document), $name);
        }
    }

    public function test_the_trade_item_selection_is_shared_between_detail_and_trade_item_documents(): void
    {
        preg_match('/tradeItem \{\s*(.*?)\n    \}\n  \}\n\}$/s', Documents::PRODUCT_DETAIL, $detail);
        preg_match('/tradeItem \{\s*(.*?)\n    \}\n  \}\n\}$/s', Documents::PRODUCT_TRADE_ITEM, $only);

        $this->assertNotEmpty($detail[1] ?? '');
        $this->assertSame(preg_replace('/\s+/', ' ', $detail[1]), preg_replace('/\s+/', ' ', $only[1]));
    }

    public function test_selection_sets_from_the_findings_are_intact(): void
    {
        $this->assertStringContainsString('discount { segmentId description type promotionType segmentType subtitle wasPriceVisible productCount multipleItemPromotion smartLabel }', Documents::PRODUCT_DETAIL);
        $this->assertStringContainsString('taxonomyPath { id name slugifiedName active }', Documents::PRODUCT_DETAIL);
        $this->assertStringContainsString('nutrients { type name value superscript dailyValue }', Documents::PRODUCT_DETAIL);
        $this->assertStringContainsString('recipeSearchV2(searchText: $text, start: $start, size: $size', Documents::RECIPE_SEARCH);
        $this->assertStringContainsString('videos { preparation { id title href duration } }', Documents::RECIPE_DETAIL);
        $this->assertStringContainsString('recipeProductSuggestionsV2(options: $o)', Documents::RECIPE_SHOPPABLE);
        $this->assertStringContainsString('legacyBonusMechanism productIds', Documents::BONUS_PROMOTIONS);
        $this->assertStringContainsString('openingDays { dayName date type openingHour { openFrom openUntil } }', Documents::STORES_SEARCH);
        $this->assertStringContainsString('orderDeliverySlots(address: $a)', Documents::DELIVERY_SLOTS);
    }
}
