<?php

namespace Tests\Feature;

use App\Domain\Suitability\Contracts;
use App\Domain\Suitability\DecisionEngine;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SuitabilityEngineTest extends TestCase
{
    public function test_source_decision_vectors_match_including_provenance_and_hashes(): void
    {
        $vectors = json_decode(file_get_contents(base_path('tests/Fixtures/suitability-vectors.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach ($vectors as $v) {
            $actual = app(DecisionEngine::class)->evaluate($v['method'], $v['product'], $v['subject'], $v['context']);
            $this->assertSame(json_encode($v['expected']), json_encode($actual), $v['name']);
        }
    }

    public function test_methods_cannot_introduce_hidden_scores_missing_guards_or_affiliate_preferences(): void
    {
        $method = json_decode(file_get_contents(database_path('schema/suitability-reference.json')), true)['builtinMethods'][0];
        foreach (['score', 'guard', 'affiliate', 'identity'] as $invalid) {
            $m = $method;
            if ($invalid === 'score') {
                $m['requirements'][0]['weight'] = 100;
            }
            if ($invalid === 'guard') {
                array_shift($m['requirements']);
            }
            if ($invalid === 'affiliate') {
                $m['requirements'][2]['product_spec_key'] = 'commission';
            }
            if ($invalid === 'identity') {
                $m['requirements'][0]['method_version'] = '2.0.0';
            }
            try {
                app(Contracts::class)->parse('method', $m);
                $this->fail('Invalid method accepted: '.$invalid);
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('decision', $e->errors());
            }
        }
    }

    public function test_subject_rejects_breed_unknown_fields_and_blank_zero_or_missing_units(): void
    {
        foreach ([['breed' => 'pug'], ['girth' => ''], ['girth' => 0, 'unit' => 'in'], ['girth' => 25], ['girth' => 25, 'unit' => 'in', 'score' => 100]] as $subject) {
            try {
                app(Contracts::class)->parse('subject', $subject);
                $this->fail('Invalid subject accepted');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('decision', $e->errors());
            }
        }
    }

    public function test_source_comparison_best_for_and_alternative_helpers_match(): void
    {
        $vectors = json_decode(file_get_contents(base_path('tests/Fixtures/suitability-helper-vectors.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach ($vectors as $v) {
            $actual = app(DecisionEngine::class)->{$v['function']}(...$v['args']);
            $this->assertSame(json_encode($v['expected']), json_encode($actual), $v['function']);
        }
    }

    public function test_nonfinite_synthetic_facts_remain_unknown_without_numeric_coercion(): void
    {
        $v = json_decode(file_get_contents(base_path('tests/Fixtures/suitability-vectors.json')), true, 512, JSON_THROW_ON_ERROR)[0];
        foreach ([NAN, INF, -INF] as $value) {
            $product = $v['product'];
            $product['facts'][2]['value'] = $value;
            $result = app(DecisionEngine::class)->evaluate($v['method'], $product, [], $v['context']);
            $this->assertSame('INSUFFICIENT_DATA', $result['eligibility_status']);
            $this->assertNull($result['score']);
            $this->assertTrue($result['manual_review_required']);
            $this->assertIsString(json_encode($result, JSON_THROW_ON_ERROR));
        }
    }
}
