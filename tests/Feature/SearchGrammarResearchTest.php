<?php

namespace Tests\Feature;

use App\Domain\Evidence\TruthPolicy;
use App\Domain\SearchGrammar\ResearchService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SearchGrammarResearchTest extends TestCase
{
    use DatabaseTransactions;

    private function businessHashes(): array
    {
        $hashes = [];
        foreach (['Product', 'Content', 'AffiliateClick', 'AuditLog'] as $table) {
            $hashes[$table] = DB::selectOne('SELECT md5(string_agg(to_jsonb(t)::text, \'\' ORDER BY id)) AS hash FROM "'.$table.'" t')->hash;
        }

        return $hashes;
    }

    public function test_research_service_matches_full_source_provenance_and_never_writes_business_records(): void
    {
        $path = base_path('.runtime/search-grammar-source.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private full source research fixture absent');
        }$fixture = json_decode(file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
        $this->travelTo(CarbonImmutable::parse($fixture->asOf));
        $before = $this->businessHashes();
        $actual = app(ResearchService::class)->build();
        $truth = app(TruthPolicy::class);
        foreach ((array) $fixture->expectedResearch as $key => $expected) {
            $this->assertSame(hash('sha256', $truth->canonical($expected)), hash('sha256', $truth->canonical($actual[$key])), $key);
        }
        $this->assertSame($before, $this->businessHashes());
        $this->assertFalse($actual['provenance']['affiliate_urls_read_for_modification']);
    }

    public function test_command_writes_only_explicit_private_new_artifacts_and_refuses_overwrites_or_public_paths(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-28T12:00:00.000Z'));
        $path = sys_get_temp_dir().'/petsmartinn-grammar-'.bin2hex(random_bytes(8)).'.json';
        $public = public_path('forbidden-private-research-'.bin2hex(random_bytes(5)).'.json');
        try {
            $this->artisan('research:grammar', ['--output' => $path])->expectsOutputToContain('"cms_mutations":false')->assertSuccessful();
            $this->assertSame(0600, fileperms($path) & 0777);
            $before = hash_file('sha256', $path);
            $this->artisan('research:grammar', ['--output' => $path])->assertFailed();
            $this->assertSame($before, hash_file('sha256', $path));
            $this->artisan('research:grammar', ['--output' => $public])->assertFailed();
            $this->assertFileDoesNotExist($public);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
