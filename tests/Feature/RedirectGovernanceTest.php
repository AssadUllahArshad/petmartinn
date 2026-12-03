<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\EditorialRecord;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class RedirectGovernanceTest extends TestCase
{
    use DatabaseTransactions;

    private function entry(string $from, string $to, string $status = 'ACTIVE'): array
    {
        return ['title' => 'Owner reviewed redirect', 'data' => ['from' => $from, 'to' => $to, 'reason' => 'Synthetic route governance regression', 'status' => $status]];
    }

    public function test_owner_can_persist_and_use_a_redirect_and_stale_updates_are_rejected(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $response = $this->postJson('/api/admin/redirects', $this->entry('/migration-old-path', '/reviews'))->assertOk();
        $record = EditorialRecord::findOrFail($response->json('id'));
        $this->get('/migration-old-path')->assertStatus(301)->assertRedirect('/reviews');
        $this->postJson('/api/admin/redirects/'.$record->id, [...$this->entry('/migration-old-path', '/guides'), 'expectedUpdatedAt' => '2000-01-01T00:00:00Z'])->assertConflict();
        $this->assertDatabaseHas('AuditLog', ['entityId' => $record->id, 'entity' => 'redirects']);
    }

    public function test_editor_protected_routes_external_targets_and_built_in_aliases_cannot_be_overridden(): void
    {
        $this->actingAs(AdminUser::factory()->create())->postJson('/api/admin/redirects', $this->entry('/migration-old', '/reviews'))->assertForbidden();
        $this->actingAs(AdminUser::factory()->owner()->create());
        foreach ([['/admin/login', '/reviews'], ['/old', 'https://evil.invalid'], ['/shop', '/reviews'], ['/old', '/private-nonexistent']] as [$from,$to]) {
            $this->postJson('/api/admin/redirects', $this->entry($from, $to))->assertStatus(400);
        }
    }

    public function test_cycles_and_duplicate_active_sources_are_refused_even_for_drafts(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $this->postJson('/api/admin/redirects', $this->entry('/migration-redirect-old', '/reviews'))->assertOk();
        $this->postJson('/api/admin/redirects', $this->entry('/migration-redirect-old', '/guides'))->assertStatus(400);
        $this->postJson('/api/admin/redirects', $this->entry('/reviews', '/migration-redirect-old', 'DRAFT'))->assertStatus(400);
        $this->postJson('/api/admin/redirects', $this->entry('/same', '/same', 'DRAFT'))->assertStatus(400);
    }
}
