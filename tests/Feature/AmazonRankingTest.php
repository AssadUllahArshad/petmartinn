<?php

namespace Tests\Feature;

use App\Domain\Amazon\Ranking;
use App\Domain\Amazon\RulePolicy;
use Tests\TestCase;

class AmazonRankingTest extends TestCase
{
    public function test_all_108_legacy_synthetic_ranking_vectors_match(): void
    {
        $vectors = json_decode(file_get_contents(base_path('tests/Fixtures/amazon-ranking.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach ($vectors as $i => $vector) {
            $items = app(RulePolicy::class)->mockItems($vector['rule']);
            $actual = app(Ranking::class)->rank($items, $vector['rule'], $vector['query']);
            $this->assertEqualsWithDelta($vector['expected'], $actual, 0.000000001, 'Source synthetic vector '.$i);
        }
    }

    public function test_live_commission_requires_unexpired_evidence_and_mock_rates_never_become_live(): void
    {
        $rule = ['commissionRate' => .1, 'commissionSource' => 'https://example.invalid/authorized-report', 'commissionVerifiedAt' => '2026-11-01T00:00:00Z', 'commissionValidUntil' => '2026-11-20T00:00:00Z'];
        $items = [['mock' => false, 'commissionRate' => .9, 'commissionSource' => 'untrusted']];
        $result = app(RulePolicy::class)->commission($items, $rule, false, strtotime('2026-11-28'));
        $this->assertNull($result[0]['commissionRate']);
        $this->assertNull($result[0]['commissionSource']);
        $this->expectException(\InvalidArgumentException::class);
        app(RulePolicy::class)->commission([['mock' => true]], $rule, false);
    }
}
