<?php

namespace Tests\Feature;

use App\Domain\Evidence\TruthPolicy;
use App\Domain\Release\ReleasePolicy;
use App\Domain\Release\RuntimeService;
use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\EditorialRecord;
use App\Models\SiteSetting;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class ReleaseRuntimeTest extends TestCase
{
    use DatabaseTransactions;

    private function policyTestControls(): void
    {
        config(['release' => ['SITE_URL' => 'https://example.test', 'PUBLIC_RELEASE_ENABLED' => 'true', 'PUBLIC_INDEX_ENABLED' => 'true', 'PUBLIC_SITEMAP_ENABLED' => 'true']]);
        $setting = SiteSetting::findOrFail('site');
        $setting->value = (object) [...(array) $setting->value, 'demoMode' => false];
        $setting->save();
    }

    public function test_default_runtime_remains_disabled_without_any_release_override(): void
    {
        config(['release.PUBLIC_RELEASE_ENABLED' => 'false']);
        $runtime = app(RuntimeService::class)->load();
        $this->assertFalse($runtime['controls']['enabled']);
        $this->assertSame([], $runtime['rows']);
        $this->assertNull($runtime['data']);
        $this->assertSame([], app(RuntimeService::class)->releaseSearch('harness'));
    }

    public function test_registered_runtime_matches_source_but_has_no_approval_or_sitemap_authority(): void
    {
        $path = base_path('.runtime/release-runtime-source.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private release runtime fixture absent');
        }
        $this->policyTestControls();
        $fixture = json_decode(file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
        $actual = app(RuntimeService::class)->load();
        foreach ((array) $fixture->expected as $key => $value) {
            $this->assertSame(hash('sha256', app(TruthPolicy::class)->canonical($value)), hash('sha256', app(TruthPolicy::class)->canonical($actual[$key])), $key);
        }
        $this->assertSame([], $actual['paths']);
        $this->assertSame([], app(ReleasePolicy::class)->selectSitemap($actual['rows'], $actual['controls']));
    }

    public function test_only_matching_actual_active_role_proofs_can_release_a_registered_path(): void
    {
        $this->policyTestControls();
        $service = app(RuntimeService::class);
        $before = $service->load();
        $row = collect($before['rows'])->first(fn ($r) => $r['entry']['path'] === '/');
        $owner = AdminUser::factory()->owner()->create();
        $editor = AdminUser::factory()->create();
        $proof = ['path' => '/', 'version' => 1, 'status' => 'RELEASE_APPROVED', 'fingerprint' => $row['fingerprint'], 'holdCleared' => true];
        foreach (['EDITOR_APPROVED', 'OWNER_APPROVED', 'QA_HTTP_200'] as $action) {
            $audit = AuditLog::forceCreate(['entity' => 'PUBLIC_RELEASE', 'entityId' => $row['entry']['id'], 'action' => $action, 'detail' => $row['fingerprint'], 'adminId' => $action === 'OWNER_APPROVED' ? $owner->id : $editor->id]);
            $proof[$action] = $audit->id;
        }
        $record = EditorialRecord::forceCreate(['kind' => 'public-release-approval', 'title' => 'Synthetic release proof', 'data' => (object) $proof]);
        $route = $service->approvedRoute('/');
        $this->assertNotNull($route);
        $this->assertTrue($route['row']['state']['released']);
        $record->data = (object) [...$proof, 'fingerprint' => 'stale'];
        $record->save();
        $this->assertNull($service->approvedRoute('/'));
        $record->data = (object) $proof;
        $record->save();
        $owner->forceFill(['active' => false])->save();
        $this->assertNull($service->approvedRoute('/'));
    }
}
