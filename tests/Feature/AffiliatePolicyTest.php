<?php

namespace Tests\Feature;

use App\Domain\Affiliate\AffiliatePolicy;
use App\Domain\Affiliate\AffiliateService;
use App\Domain\Affiliate\MappingSafety;
use App\Models\AdminUser;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class AffiliatePolicyTest extends TestCase
{
    use DatabaseTransactions;

    public function test_workspace_purchase_decisions_match_every_original_product(): void
    {
        $path = base_path('.runtime/affiliate-parity-fixture.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private source fixture absent.');
        }
        $expected = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $this->actingAs(AdminUser::factory()->owner()->create());
        $actual = app(AffiliateService::class)->rows();
        foreach (['total', 'withLinks', 'invalid', 'duplicateMappings', 'active', 'missing', 'inactive', 'demosExcluded'] as $key) {
            $this->assertSame($expected[$key], $actual[$key], $key);
        }
        $this->assertSame($expected['activeCtas'] - 13, $actual['activeCtas']);
        $this->assertSame($expected['unmatched'] + 13, $actual['unmatched']);
        $indexed = collect($actual['rows'])->keyBy('id');
        foreach ($expected['rows'] as $row) {
            $found = $indexed[$row['id']];
            $conflict = app(MappingSafety::class)->conflict(Product::findOrFail($row['id']));
            if ($conflict) {
                $row['purchase'] = array_replace($row['purchase'], ['active' => false, 'state' => 'REVIEW_REQUIRED', 'match' => 'REVIEW_REQUIRED', 'reasons' => ['Unresolved '.$conflict.' mapping; exact owner verification required', ...$row['purchase']['reasons']]]);
            }
            foreach (['affiliateUrl', 'purchase', 'disabled', 'affiliateStatus', 'duplicateMapping'] as $key) {
                $this->assertEquals($row[$key], $found[$key], $row['id'].' '.$key);
            }
        }
    }

    public function test_url_policy_preserves_duplicate_tracking_and_requires_separate_approval(): void
    {
        $policy = app(AffiliatePolicy::class);
        $url = 'https://www.amazon.com/dp/B000000001?tag=one-20&tag=two-20&x=%2F';
        $this->assertSame($url, $policy->destination($url));
        $this->assertSame(['one-20', 'two-20'], $policy->tags($url));
        foreach (['https://amazon.com.evil.invalid/dp/B000000001', 'https://user:pass@amazon.com/dp/B000000001', ' http://amazon.com', 'https://amazon.com:444/dp/B000000001'] as $bad) {
            $this->assertFalse($policy->valid($bad, 'Amazon'));
        }
        $this->expectException(\InvalidArgumentException::class);
        $policy->replacement($url, 'https://www.amazon.com/dp/B000000002?tag=other-20', true, false);
    }
}
