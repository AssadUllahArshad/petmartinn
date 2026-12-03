<?php

namespace Tests\Feature;

use App\Domain\ActionControl\ActionPolicy;
use Tests\TestCase;

class ActionControlTest extends TestCase
{
    public function test_source_graph_decision_reentry_and_matching_vectors_match(): void
    {
        $vectors = json_decode(file_get_contents(base_path('tests/Fixtures/action-control-vectors.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach ($vectors as $v) {
            try {
                $result = app(ActionPolicy::class)->{$v['function']}(...$v['args']);
                if ($v['error'] !== null) {
                    $this->fail('Expected rejection: '.$v['function']);
                }$this->assertSame(json_encode($v['expected']), json_encode($result), $v['function']);
            } catch (\InvalidArgumentException $e) {
                $this->assertSame($v['error'], $e->getMessage(), $v['function']);
            }
        }
    }

    public function test_preserved_action_register_still_requires_human_resolution_and_covers_all_gates(): void
    {
        $register = json_decode(file_get_contents(database_path('schema/research/action-control.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(29, $register['actions']);
        $this->assertTrue(app(ActionPolicy::class)->validateGraph($register['actions']));
        $this->assertCount(93, $register['gate_coverage']);
        $this->assertSame([], $register['decision_events']);
        foreach ($register['actions'] as $action) {
            $this->assertContains($action['primary_resolver'], ActionPolicy::RESOLVERS);
            $this->assertNotSame('RESOLVED', $action['status']);
        }
        foreach ($register['candidates'] as $candidate) {
            $this->assertContains($candidate['status'], ['BLOCKED_CRITICAL', 'LONG_TERM_HOLD']);
            $this->assertFalse($candidate['PUBLIC']);
            $this->assertFalse($candidate['INDEX']);
            $this->assertFalse($candidate['SITEMAP']);
        }
    }
}
