<?php

namespace Tests\Feature;

use App\Domain\Evidence\ManifestFingerprint;
use App\Models\AdminUser;
use App\Models\ContentAudit;
use App\Models\EvidenceSource;
use App\Models\PageManifest;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class ContentAuditWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    public function test_all_50_existing_source_fingerprints_match_without_rewriting_imported_audits(): void
    {
        $path = base_path('.runtime/manifest-fingerprint-fixture.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private source fingerprint fixture absent.');
        }$rows = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $service = app(ManifestFingerprint::class);
        foreach ($rows as $row) {
            $this->assertSame($row['expected'], $service->calculate($row['id']), 'Source fingerprint mismatch for '.$row['id']);
        }
    }

    public function test_audit_binds_the_current_snapshot_and_is_append_only(): void
    {
        $this->actingAs($admin = AdminUser::factory()->create());
        $page = PageManifest::orderBy('id')->firstOrFail();
        $source = EvidenceSource::factory()->create(['verifiedAt' => now(), 'status' => 'ACTIVE']);
        $r = $this->postJson('/api/admin/content-audits', ['title' => 'Actual named review', 'data' => ['pageId' => $page->id, 'gates' => json_encode((object) ['factual_pass' => true]), 'evidence' => json_encode((object) ['factual_pass' => [$source->id]])]])->assertOk();
        $audit = ContentAudit::findOrFail($r->json('id'));
        $this->assertSame($admin->id, $audit->reviewerId);
        $this->assertSame(app(ManifestFingerprint::class)->calculate($page->id), $audit->evidence->_snapshot);
        $this->postJson('/api/admin/content-audits/'.$audit->id, ['title' => 'Overwrite historical review', 'data' => ['pageId' => $page->id, 'gates' => '{}', 'evidence' => '{}']])->assertStatus(400);
    }

    public function test_a_passing_gate_requires_fresh_verified_source_coverage(): void
    {
        $this->actingAs(AdminUser::factory()->create());
        $page = PageManifest::orderBy('id')->firstOrFail();
        $this->postJson('/api/admin/content-audits', ['title' => 'Unsupported passing review', 'data' => ['pageId' => $page->id, 'gates' => '{"factual_pass":true}', 'evidence' => '{}']])->assertStatus(400);
    }
}
