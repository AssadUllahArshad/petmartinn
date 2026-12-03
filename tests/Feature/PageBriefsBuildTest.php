<?php

namespace Tests\Feature;

use App\Domain\Evidence\TruthPolicy;
use App\Domain\PageBriefs\BriefService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PageBriefsBuildTest extends TestCase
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
        $path = base_path('.runtime/page-briefs-source.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private source planning fixture absent');
        }$fixture = json_decode(file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
        $this->travelTo(CarbonImmutable::parse($fixture->asOf));
        $before = $this->businessHashes();
        $actual = app(BriefService::class)->build($fixture->asOf);
        $truth = app(TruthPolicy::class);
        foreach ((array) $fixture->expected as $key => $value) {
            if ($key === 'existingCorpus') {
                // The source inventory query has no ORDER BY; compare its rows by stable identity.
                usort($value->content, fn ($a, $b) => strcmp($a->id, $b->id));
            }
            $this->assertSame(hash('sha256', $truth->canonical($value)), hash('sha256', $truth->canonical($actual[$key])), $key);
        }
        $this->assertSame($before, $this->businessHashes());
        $this->assertSame(0, $actual['summary']['contentGenerationAllowed']);
        $this->assertSame(0, $actual['summary']['databaseWrites']);
    }

    public function test_private_cli_exports_exact_briefs_without_business_writes(): void
    {
        $asOf = '2026-11-28T12:00:00.000Z';
        $this->travelTo(CarbonImmutable::parse($asOf));
        $path = sys_get_temp_dir().'/petsmartinn-briefs-'.bin2hex(random_bytes(8)).'.json';
        $before = $this->businessHashes();
        try {
            $this->artisan('research:briefs', ['--as-of' => $asOf, '--output' => $path])->expectsOutputToContain('"publication_authorized":false')->assertSuccessful();
            $result = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            $this->assertCount(10, $result['briefs']);
            $this->assertSame(0, $result['summary']['contentGenerationAllowed']);
            $this->assertSame(0600, fileperms($path) & 0777);
            $this->assertSame($before, $this->businessHashes());
            $this->artisan('research:briefs', ['--as-of' => $asOf, '--output' => $path])->assertFailed();
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
