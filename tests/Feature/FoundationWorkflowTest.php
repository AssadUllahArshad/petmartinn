<?php

namespace Tests\Feature;

use App\Casts\JsonNull;
use App\Domain\Admin\ResourceRegistry;
use App\Domain\Evidence\FoundationPolicy;
use App\Domain\Evidence\TruthPolicy;
use App\Models\AdminUser;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class FoundationWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private function metadata(): object
    {
        return (object) ['version' => 'product-truth-v1', 'product_status' => 'UNKNOWN', 'profile' => null, 'references' => [], 'images' => [], 'claims' => [], 'methodology' => 'EDITORIAL_RESEARCH', 'test_evidence_ids' => [], 'affiliate_status' => 'MISSING', 'affiliate_last_checked' => null, 'editorial_approved_by' => null];
    }

    private function payload(Product $p, object $metadata): array
    {
        return ['title' => 'Foundation regression', 'data' => ['productId' => $p->id, 'metadata' => json_encode($metadata)], 'expectedUpdatedAt' => $p->getRawOriginal('updatedAt')];
    }

    public function test_foundation_resolution_matches_all_110_source_product_groups(): void
    {
        $path = base_path('.runtime/foundation-parity-fixture.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private source fixture absent.');
        }$fixture = json_decode(file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
        $policy = app(FoundationPolicy::class);
        $truth = app(TruthPolicy::class);
        foreach ($fixture->groups as $g) {
            $this->assertSame($truth->canonical($g->expected), $truth->canonical($policy->resolve($g->observations, $truth->timestamp($fixture->asOf))));
        }
    }

    public function test_foundation_metadata_save_preserves_other_research_and_held_affiliate_destinations(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $url = 'https://example.invalid/exact?tag=one&tag=two';
        $p = Product::factory()->create(['affiliateUrl' => $url, 'research' => (object) ['unknown' => (object) [], 'affiliateControl' => (object) ['disabled' => true]]]);
        $this->postJson('/api/admin/product-truth/'.$p->id, $this->payload($p, $this->metadata()))->assertOk();
        $fresh = $p->fresh();
        $this->assertSame($url, $fresh->affiliateUrl);
        $this->assertTrue($fresh->research->affiliateControl->disabled);
        $this->assertInstanceOf(\stdClass::class, $fresh->research->unknown);
        $this->assertSame('product-truth-v1', $fresh->research->truth->version);
        $this->assertDatabaseHas('AuditLog', ['entity' => 'product-truth', 'entityId' => $p->id]);
    }

    public function test_forged_approval_unknown_owners_and_unsupported_metadata_cannot_be_saved(): void
    {
        $this->actingAs(AdminUser::factory()->create());
        $p = Product::factory()->create();
        $metadata = $this->metadata();
        $metadata->editorial_approved_by = 'forged-owner';
        $this->postJson('/api/admin/product-truth/'.$p->id, $this->payload($p, $metadata))->assertStatus(400);
        $metadata = $this->metadata();
        $metadata->references = [(object) ['kind' => 'PRODUCT', 'id' => 'missing-product', 'review_status' => 'UNRESOLVED', 'evidence_source_ids' => []]];
        $this->postJson('/api/admin/product-truth/'.$p->id, $this->payload($p, $metadata))->assertStatus(400);
        $metadata = $this->metadata();
        $metadata->fabricated_product_facts = (object) ['species' => 'DOG'];
        $this->postJson('/api/admin/product-truth/'.$p->id, $this->payload($p, $metadata))->assertStatus(400);
    }

    public function test_hands_on_method_requires_actual_verified_test_evidence_and_identity_cannot_change(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $p = Product::factory()->create();
        $other = Product::factory()->create();
        $metadata = $this->metadata();
        $metadata->methodology = 'HANDS_ON_TESTED';
        $metadata->test_evidence_ids = ['missing-evidence'];
        $this->postJson('/api/admin/product-truth/'.$p->id, $this->payload($p, $metadata))->assertStatus(400);
        $payload = $this->payload($p, $this->metadata());
        $payload['data']['productId'] = $other->id;
        $this->postJson('/api/admin/product-truth/'.$p->id, $payload)->assertStatus(400);
    }

    public function test_cross_language_dates_and_root_json_null_have_exact_canonical_forms(): void
    {
        $policy = app(TruthPolicy::class);
        $this->assertSame('"2026-11-28T00:00:00.123Z"', $policy->canonical(new \DateTimeImmutable('2026-11-28T00:00:00.123Z')));
        $this->assertSame('null', $policy->canonical(new JsonNull));
        $this->assertSame('UNKNOWN', app(FoundationPolicy::class)->state([]));
    }

    public function test_all_nine_evidence_lists_and_product_truth_panel_render_persisted_data(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        foreach (array_keys(ResourceRegistry::EVIDENCE) as $resource) {
            $this->get('/admin/'.$resource)->assertOk()->assertSee('Evidence stays private');
        }
        $product = Product::factory()->create();
        $this->get('/admin/products/'.$product->id)->assertOk()->assertSee('Canonical product truth')->assertSee('IMAGE RIGHTS UNRESOLVED');
        $this->get('/admin/product-truth/'.$product->id)->assertOk();
    }
}
