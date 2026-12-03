<?php

namespace Tests\Feature;

use App\Domain\Frontend\SearchSuggestions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class SearchSuggestionsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_public_api_matches_source_order_deduplication_limits_and_first_query_value(): void
    {
        $path = base_path('tests/Fixtures/search-suggestions-source.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Source API fixture absent');
        }
        foreach (json_decode(file_get_contents($path), true) as $row) {
            $this->getJson('/api/search/suggestions'.($row['raw'] ? '?'.$row['raw'] : ''))->assertOk()->assertExactJson($row['expected'])->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Robots-Tag', 'noindex');
        }
    }

    public function test_source_discovery_topics_and_unicode_term_helpers_match(): void
    {
        foreach (json_decode(file_get_contents(base_path('tests/Fixtures/search-discovery-vectors.json')), true) as $vector) {
            $this->assertSame($vector['expected'], app(SearchSuggestions::class)->{$vector['fn']}(...$vector['args']));
        }
    }
}
