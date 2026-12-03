<?php

namespace Tests\Feature;

use App\Domain\Evidence\TruthPolicy;
use App\Domain\Seo\IndexPreparationService;
use App\Models\AdminUser;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class IndexPreparationTest extends TestCase
{
    use DatabaseTransactions;

    private function businessHashes(): array
    {
        $hashes = [];
        foreach (['Product', 'Content', 'PageManifest', 'RelatedContent', 'AffiliateClick', 'UseCaseMethod', 'UseCaseEvaluation', 'AuditLog'] as $table) {
            $hashes[$table] = DB::selectOne('SELECT md5(string_agg(to_jsonb(t)::text, \'\' ORDER BY to_jsonb(t)::text)) AS hash FROM "'.$table.'" t')->hash;
        }

        return $hashes;
    }

    public function test_current_data_reproduces_source_private_plan_without_any_business_changes(): void
    {
        $path = base_path('.runtime/url-preparation-source.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private source planning fixture absent');
        }$fixture = json_decode(file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
        $this->travelTo(CarbonImmutable::parse($fixture->asOf));
        $before = $this->businessHashes();
        $this->actingAs(AdminUser::where('role', 'OWNER')->where('active', true)->firstOrFail());
        $expected = json_decode(json_encode($fixture->expected, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $actual = app(IndexPreparationService::class)->build($fixture->asOf);
        $truth = app(TruthPolicy::class);
        foreach ($expected as $key => $value) {
            if ($key === 'canonicalOwners') {
                // Source content inventory has no ORDER BY. Compare rows deterministically by owner ID.
                $sourceContent = array_values(array_filter($value, fn ($r) => $r['relationship'] === 'EXISTING_CONTENT_OWNER'));
                $targetContent = array_values(array_filter($actual[$key], fn ($r) => $r['relationship'] === 'EXISTING_CONTENT_OWNER'));
                usort($sourceContent, fn ($a, $b) => strcmp($a['preferred_owner'], $b['preferred_owner']));
                usort($targetContent, fn ($a, $b) => strcmp($a['preferred_owner'], $b['preferred_owner']));
                $value = [...$sourceContent, ...array_values(array_filter($value, fn ($r) => $r['relationship'] !== 'EXISTING_CONTENT_OWNER'))];
                $actual[$key] = [...$targetContent, ...array_values(array_filter($actual[$key], fn ($r) => $r['relationship'] !== 'EXISTING_CONTENT_OWNER'))];
            }
            $this->assertSame(hash('sha256', $truth->canonical($value)), hash('sha256', $truth->canonical($actual[$key])), $key);
        }
        $this->assertSame($before, $this->businessHashes());
        $this->assertSame([], $actual['approvedFacetLandings']);
        $this->assertSame([], $actual['sitemapPlan']['families']);
        foreach ($actual['proofs'] as $proof) {
            $this->assertFalse($proof['INDEX_ELIGIBLE']);
            $this->assertFalse($proof['SITEMAP_INCLUDED']);
            $this->assertNull($proof['state']['canonical_target']);
        }
    }
}
