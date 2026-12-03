<?php

namespace Tests\Feature;

use App\Domain\Evidence\TruthPolicy;
use App\Domain\SearchGrammar\GrammarEngine;
use App\Domain\SearchGrammar\ResearchCompiler;
use Tests\TestCase;

class SearchGrammarTest extends TestCase
{
    public function test_source_combination_gates_and_semantic_tokens_match(): void
    {
        $vectors = json_decode(file_get_contents(base_path('tests/Fixtures/search-grammar-vectors.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach ($vectors as $v) {
            $this->assertSame(json_encode($v['expected']), json_encode(app(GrammarEngine::class)->{$v['function']}(...$v['args'])), $v['function']);
        }
    }

    public function test_strategic_grammars_keep_explicit_data_and_unique_value_requirements(): void
    {
        $reference = app(GrammarEngine::class)->reference();
        $this->assertCount(20, $reference['grammars']);
        $this->assertCount(48, $reference['seeds']);
        foreach ($reference['grammars'] as $grammar) {
            $this->assertNotEmpty($grammar['required_data']);
            $this->assertNotEmpty($grammar['unique_value_potential']);
        }
        $budget = collect($reference['grammars'])->firstWhere('grammar_id', 'M');
        $this->assertSame('HOLD', $budget['status']);
    }

    public function test_observed_query_compiler_matches_source_without_inventing_metrics_or_entities(): void
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/search-grammar-compiler.json')), false, 512, JSON_THROW_ON_ERROR);
        $before = json_encode($fixture->keywords);
        $actual = app(ResearchCompiler::class)->buildResearch($fixture->keywords, $fixture->types, $fixture->truths);
        $this->assertSame(json_encode($fixture->expected), json_encode($actual));
        $this->assertSame($before, json_encode($fixture->keywords));
    }

    public function test_full_preserved_keyword_dataset_matches_source_compiler(): void
    {
        $path = base_path('.runtime/search-grammar-source.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private full source grammar fixture absent');
        }$fixture = json_decode(file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
        $actual = app(ResearchCompiler::class)->buildResearch($fixture->keywords, $fixture->types, $fixture->truths);
        $truth = app(TruthPolicy::class);
        foreach (['variables', 'rows', 'preclusters', 'combinations', 'registry', 'real_product_ids', 'budget_policy', 'locations_approved'] as $key) {
            $this->assertSame(hash('sha256', $truth->canonical($fixture->expected->{$key})), hash('sha256', $truth->canonical($actual[$key])), $key);
        }
    }
}
