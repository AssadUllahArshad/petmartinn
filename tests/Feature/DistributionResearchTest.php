<?php

namespace Tests\Feature;

use App\Domain\ExternalDistribution\ResearchService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DistributionResearchTest extends TestCase
{
    use DatabaseTransactions;

    public function test_all_preserved_distribution_phases_validate_without_publication_or_business_writes(): void
    {
        $before = [];
        foreach (['Content', 'Product', 'AffiliateClick', 'ProductSpec', 'EditorialRecord', 'AuditLog'] as $table) {
            $before[$table] = DB::selectOne('SELECT md5(string_agg(to_jsonb(t)::text, \'\' ORDER BY to_jsonb(t)::text)) AS hash FROM "'.$table.'" t')->hash;
        }
        foreach (['p1', 'p2', 'p25', 'p26', 'p27'] as $phase) {
            $result = app(ResearchService::class)->build($phase, '2026-11-28T12:00:00.000Z', $phase === 'p1');
            $this->assertFalse($result['publication_authorized']);
            $this->assertSame(0, $result['database_writes']);
            $this->assertSame(0, $result['messages_sent']);
            $this->assertSame(0, $result['accounts_created']);
        }
        foreach ($before as $table => $hash) {
            $this->assertSame($hash, DB::selectOne('SELECT md5(string_agg(to_jsonb(t)::text, \'\' ORDER BY to_jsonb(t)::text)) AS hash FROM "'.$table.'" t')->hash);
        }
    }

    public function test_private_cli_export_is_exclusive_and_does_not_authorize_external_actions(): void
    {
        $path = sys_get_temp_dir().'/petsmartinn-distribution-'.bin2hex(random_bytes(8)).'.json';
        try {
            $this->artisan('research:distribution', ['phase' => 'p2', '--as-of' => '2026-11-28T12:00:00.000Z', '--output' => $path])->expectsOutputToContain('"publication_authorized":false')->assertSuccessful();
            $value = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('p2', $value['phase']);
            $this->assertFalse($value['publication_authorized']);
            $this->assertSame(0600, fileperms($path) & 0777);
            $this->artisan('research:distribution', ['phase' => 'p2', '--output' => $path])->assertFailed();
            $this->artisan('research:distribution', ['phase' => '../invalid'])->assertFailed();
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
