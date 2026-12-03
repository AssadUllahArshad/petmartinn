<?php

namespace Tests\Feature;

use App\Domain\Frontend\CatalogQuery;
use Tests\TestCase;

class CatalogQueryTest extends TestCase
{
    public function test_source_catalog_parser_rejects_duplicate_non_decimal_non_finite_and_unbounded_values(): void
    {
        foreach (json_decode(file_get_contents(base_path('tests/Fixtures/catalog-query-vectors.json')), true) as $index => $vector) {
            $actual = app(CatalogQuery::class)->queryFrom($vector['params']);
            $this->assertEquals($vector['expected'], $actual, 'Catalog query '.$index);
            $this->assertSame(array_keys($vector['expected']), array_keys($actual), 'Omitted fields '.$index);
        }
    }
}
