<?php

namespace Tests\Feature;

use App\Domain\Evidence\TruthPolicy;
use Tests\TestCase;

class TruthPolicyTest extends TestCase
{
    public function test_php_resolution_matches_all_source_captured_product_observation_groups(): void
    {
        $file = base_path('.runtime/truth-parity-fixture.json');
        if (! is_file($file)) {
            $this->markTestSkipped('Private source-derived policy fixture not present.');
        }
        $fixture = json_decode(file_get_contents($file), false, 512, JSON_THROW_ON_ERROR);
        $policy = app(TruthPolicy::class);
        $now = $policy->timestamp($fixture->asOf);
        foreach ($fixture->groups as $group) {
            $actual = $policy->resolve($group->observations, $now);
            $this->assertSame($policy->canonical($group->expected), $policy->canonical($actual), 'Product policy mismatch: '.$group->productId);
        }
    }

    public function test_unknown_false_zero_and_exclusion_are_not_conflated(): void
    {
        $policy = app(TruthPolicy::class);
        $this->assertSame('UNKNOWN', $policy->state(null));
        $this->assertSame('VERIFIED_FALSE', $policy->state(false));
        $this->assertSame('KNOWN', $policy->state(0));
        $specs = [['key' => 'front', 'value' => false, 'unit' => null, 'conflict' => false, 'observationId' => 'actual-observation'], ['key' => 'capacity', 'value' => 0, 'unit' => null, 'conflict' => false, 'observationId' => 'zero-observation']];
        $result = $policy->score($specs, [['key' => 'front', 'op' => 'eq', 'value' => false], ['key' => 'capacity', 'op' => 'gte', 'value' => 0]], [], 'test-v1');
        $this->assertSame('eligible', $result['eligibilityStatus']);
        $result = $policy->score($specs, [['key' => 'missing', 'op' => 'eq', 'value' => false]], [], 'test-v1');
        $this->assertSame('insufficient_data', $result['eligibilityStatus']);
        $this->assertNull($result['score']);
        $result = $policy->score($specs, [['key' => 'front', 'op' => 'eq', 'value' => false]], [['key' => 'capacity', 'op' => 'eq', 'value' => 0]], 'test-v1');
        $this->assertSame('ineligible', $result['eligibilityStatus']);
    }
}
