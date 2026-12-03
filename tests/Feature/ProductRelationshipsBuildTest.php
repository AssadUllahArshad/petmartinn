<?php

namespace Tests\Feature;

use App\Domain\Evidence\TruthPolicy;
use App\Domain\ProductRelationships\RelationshipService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductRelationshipsBuildTest extends TestCase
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
        $path = base_path('.runtime/product-relationships-source.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private source planning fixture absent');
        }$fixture = json_decode(file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
        $this->travelTo(CarbonImmutable::parse($fixture->asOf));
        $before = $this->businessHashes();
        $actual = app(RelationshipService::class)->build($fixture->asOf);
        $truth = app(TruthPolicy::class);
        foreach ((array) $fixture->expected as $key => $value) {
            if ($key === 'existingCorpus') {
                // The source inventory query has no ORDER BY; compare its rows by stable identity.
                usort($value->content, fn ($a, $b) => strcmp($a->id, $b->id));
            }
            $this->assertSame(hash('sha256', $truth->canonical($value)), hash('sha256', $truth->canonical($actual[$key])), $key);
        }
        $this->assertSame($before, $this->businessHashes());
        $this->assertSame(0, $actual['summary']['verifiedRelationships']);
        $this->assertSame(0, $actual['summary']['newDatabaseRelationships']);
    }
}
