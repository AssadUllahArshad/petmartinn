<?php

namespace Tests\Feature;

use App\Domain\Editorial\ResearchLibrary;
use App\Domain\Evidence\TruthPolicy;
use App\Domain\PageBriefs\BriefService;
use App\Domain\PrivateTemplates\PreviewService;
use App\Models\AdminUser;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PrivatePreviewServiceTest extends TestCase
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
        $path = base_path('.runtime/private-templates-source.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private source planning fixture absent');
        }$fixture = json_decode(file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
        $this->travelTo(CarbonImmutable::parse($fixture->asOf));
        $before = $this->businessHashes();
        $this->actingAs(AdminUser::where('role', 'OWNER')->where('active', true)->firstOrFail());
        $run = app(ResearchLibrary::class)->read('docs/data-governance/2026-11-01/step-8/RUN.json');
        $snapshot = app(BriefService::class)->build($run->as_of);
        $contexts = app(PreviewService::class)->contexts($snapshot, $fixture->asOf);
        $truth = app(TruthPolicy::class);
        foreach ($fixture->expected->contexts as $index => $expected) {
            usort($expected->affiliates, fn ($a, $b) => strcmp($a->product_id, $b->product_id));
            $this->assertSame(hash('sha256', $truth->canonical($expected)), hash('sha256', $truth->canonical($contexts[$index])), (string) $index);
        }
        try {
            app(PreviewService::class)->build($fixture->asOf);
            $this->fail('Stale archive accepted');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Step 8 revalidation required', $exception->getMessage());
        }
        $this->assertSame($before, $this->businessHashes());
    }
}
