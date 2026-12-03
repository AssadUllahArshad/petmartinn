<?php

namespace Tests\Feature;

use App\Domain\Affiliate\AffiliateService;
use App\Models\AdminUser;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class AffiliateWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private function payload(Product $p): array
    {
        return ['affiliateUrl' => $p->affiliateUrl, 'expectedUpdatedAt' => $p->getRawOriginal('updatedAt'), 'disabled' => false, 'replacementApproved' => false, 'trackingChangeApproved' => false, 'verification' => ['state' => 'OWNER_VERIFIED', 'note' => 'Checked exact model and size', 'destinationTitle' => 'Exact product title', 'checkedVariant' => 'Medium blue', 'evidenceUrl' => 'https://example.invalid/reference', 'exactMatchChecked' => true]];
    }

    public function test_owner_verification_records_bound_evidence_without_changing_exact_url(): void
    {
        $owner = AdminUser::factory()->owner()->create();
        $this->actingAs($owner);
        $p = Product::factory()->create(['affiliateUrl' => 'https://www.amazon.com/dp/B000000001?tag=original-20&tag=second-20', 'merchant' => 'Amazon', 'research' => (object) ['untouched' => (object) ['empty' => (object) []]]]);
        app(AffiliateService::class)->verify($p->id, $this->payload($p));
        $fresh = $p->fresh();
        $this->assertSame($p->affiliateUrl, $fresh->affiliateUrl);
        $this->assertSame('OWNER_VERIFIED', $fresh->research->affiliateControl->verification->state);
        $this->assertSame($p->id, $fresh->research->affiliateControl->match->productId);
        $this->assertInstanceOf(\stdClass::class, $fresh->research->untouched->empty);
        $this->assertDatabaseHas('AuditLog', ['entityId' => $p->id, 'adminId' => $owner->id, 'action' => 'affiliate_destination_updated']);
    }

    public function test_editor_cannot_verify_and_wrong_variant_is_held(): void
    {
        $p = Product::factory()->create(['affiliateUrl' => 'https://example.invalid/product', 'merchant' => 'Other']);
        $this->actingAs(AdminUser::factory()->create())->postJson('/api/admin/affiliate-links/'.$p->id.'/verify', $this->payload($p))->assertForbidden();
        $this->actingAs(AdminUser::factory()->owner()->create());
        $payload = $this->payload($p);
        $payload['verification']['state'] = 'WRONG_VARIANT';
        app(AffiliateService::class)->verify($p->id, $payload);
        $this->assertTrue($p->fresh()->research->affiliateControl->disabled);
    }

    public function test_unapproved_replacement_and_stale_verification_do_not_write(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $p = Product::factory()->create(['affiliateUrl' => 'https://example.invalid/original', 'merchant' => 'Other']);
        $payload = $this->payload($p);
        $payload['affiliateUrl'] = 'https://example.invalid/new';
        $this->postJson('/api/admin/affiliate-links/'.$p->id.'/verify', $payload)->assertStatus(400);
        $payload = $this->payload($p);
        $payload['expectedUpdatedAt'] = '2000-01-01T00:00:00Z';
        $this->postJson('/api/admin/affiliate-links/'.$p->id.'/verify', $payload)->assertConflict();
        $this->assertSame($p->affiliateUrl, $p->fresh()->affiliateUrl);
    }
}
