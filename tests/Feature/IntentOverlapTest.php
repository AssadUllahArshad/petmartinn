<?php

namespace Tests\Feature;

use App\Domain\IntentValidation\OverlapPolicy;
use Tests\TestCase;

class IntentOverlapTest extends TestCase
{
    public function test_source_overlap_policy_and_all_preserved_serp_urls_match_without_rewriting_inputs(): void
    {
        $vectors = json_decode(file_get_contents(base_path('tests/Fixtures/intent-overlap-vectors.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach ($vectors as $index => $v) {
            $before = json_encode($v['args']);
            try {
                $result = app(OverlapPolicy::class)->{$v['function']}(...$v['args']);
                $this->assertFalse($v['error'], 'Expected rejection '.$index);
                $this->assertSame(json_encode($v['expected']), json_encode($result), $index.' '.$v['function']);
            } catch (\InvalidArgumentException $e) {
                $this->assertTrue($v['error'], $index.' '.$v['function']);
            }$this->assertSame($before, json_encode($v['args']));
        }
    }
}
