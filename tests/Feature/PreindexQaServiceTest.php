<?php

namespace Tests\Feature;

use App\Domain\Evidence\TruthPolicy;
use App\Domain\PreindexQa\QaService;
use App\Models\AdminUser;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PreindexQaServiceTest extends TestCase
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
        $path = base_path('.runtime/preindex-qa-source.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private source planning fixture absent');
        }$fixture = json_decode(file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
        $this->travelTo(CarbonImmutable::parse($fixture->asOf));
        $before = $this->businessHashes();
        $this->actingAs(AdminUser::where('role', 'OWNER')->where('active', true)->firstOrFail());
        $expected = json_decode(json_encode($fixture->expected, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $previews = json_decode(file_get_contents(base_path('.runtime/link-planning-source.json')), true, 512, JSON_THROW_ON_ERROR)['expected'];
        $replay = ['contexts' => $previews['previewContexts'], 'previews' => $previews['previews']];
        $actual = app(QaService::class)->evaluate($fixture->asOf, $replay);
        $truth = app(TruthPolicy::class);
        foreach ($expected as $index => $value) {
            $this->assertSame(hash('sha256', $truth->canonical($value)), hash('sha256', $truth->canonical($actual[$index])), (string) $index);
            $this->assertFalse($actual[$index]['PUBLICATION_ELIGIBLE_NOW']);
            $this->assertFalse($actual[$index]['INDEX_ELIGIBLE_NOW']);
        }
        try {
            app(QaService::class)->build($fixture->asOf);
            $this->fail('Stale archive accepted');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Step 8 revalidation required', $exception->getMessage());
        }
        $this->assertSame($before, $this->businessHashes());
    }
}
