<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\EvidenceSource;
use App\Models\Product;
use App\Models\ProductSpec;
use App\Models\UseCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class EvidenceWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private function data(Product $product, EvidenceSource $source): array
    {
        return ['title' => 'Documented harness handle', 'data' => ['productId' => $product->id, 'specKey' => 'handle', 'specValue' => 'false', 'valueState' => 'VERIFIED_FALSE', 'valueType' => 'BOOLEAN', 'sourceId' => $source->id, 'verifiedAt' => '2026-01-01T00:00:00.000Z', 'confidence' => '0.9', 'isVolatile' => 'false', 'decisionCritical' => 'true', 'resolution' => 'UNRESOLVED', 'conflictNotes' => '']];
    }

    public function test_false_observation_is_persisted_without_becoming_unknown_and_cannot_be_rewritten(): void
    {
        $this->actingAs(AdminUser::factory()->create());
        $product = Product::factory()->create();
        $source = EvidenceSource::factory()->create(['verifiedAt' => '2026-01-01T00:00:00.000Z']);
        $data = $this->data($product, $source);
        $response = $this->postJson('/api/admin/product-specs', $data)->assertOk();
        $spec = ProductSpec::findOrFail($response->json('id'));
        $this->assertFalse($spec->specValue);
        $this->assertSame('VERIFIED_FALSE', $spec->valueState);
        $data['data']['specValue'] = 'true';
        $data['data']['valueState'] = 'KNOWN';
        $this->postJson('/api/admin/product-specs/'.$spec->id, $data)->assertStatus(400);
        $this->assertFalse($spec->fresh()->specValue);
    }

    public function test_in_use_source_provenance_and_owner_resolution_are_protected(): void
    {
        $this->actingAs(AdminUser::factory()->create());
        $product = Product::factory()->create();
        $source = EvidenceSource::factory()->create(['sourceType' => 'MANUFACTURER', 'verifiedAt' => '2026-01-01T00:00:00.000Z']);
        $data = $this->data($product, $source);
        $response = $this->postJson('/api/admin/product-specs', $data)->assertOk();
        $data['data']['resolution'] = 'SELECTED';
        $data['data']['conflictNotes'] = 'Reviewed source evidence';
        $this->postJson('/api/admin/product-specs/'.$response->json('id'), $data)->assertStatus(400);
        $this->postJson('/api/admin/evidence-sources/'.$source->id, ['title' => 'Changed source', 'data' => ['url' => 'https://example.invalid/different', 'sourceType' => 'MANUFACTURER', 'verifiedAt' => '2026-01-01', 'notes' => '', 'status' => 'ACTIVE']])->assertStatus(400);
        $this->assertSame('https://example.invalid/source', $source->fresh()->url);
    }

    public function test_unknown_needs_a_reason_and_synthetic_ratings_are_refused(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $product = Product::factory()->create();
        $source = EvidenceSource::factory()->create(['verifiedAt' => '2026-01-01T00:00:00.000Z']);
        $data = $this->data($product, $source);
        $data['data']['specValue'] = 'null';
        $data['data']['valueState'] = 'UNKNOWN';
        $this->postJson('/api/admin/product-specs', $data)->assertStatus(400);
        $data['data']['stateReason'] = 'Manufacturer does not specify this attribute';
        $this->postJson('/api/admin/product-specs', $data)->assertOk();
        $data['data']['specKey'] = 'comfort_score';
        $this->postJson('/api/admin/product-specs', $data)->assertStatus(400);
    }

    public function test_use_case_rules_require_a_new_version_and_metrics_are_append_only(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $data = ['title' => 'Documented feature screen', 'data' => ['slug' => 'migration-evidence-test', 'methodVersion' => 'v1', 'requirements' => '[{"key":"handle","op":"eq","value":false}]', 'exclusions' => '[]']];
        $response = $this->postJson('/api/admin/use-cases', $data)->assertOk();
        $case = UseCase::findOrFail($response->json('id'));
        $data['expectedUpdatedAt'] = $case->getRawOriginal('updatedAt');
        $data['data']['requirements'] = '[{"key":"handle","op":"eq","value":true}]';
        $this->postJson('/api/admin/use-cases/'.$case->id, $data)->assertStatus(400);
        $this->assertDatabaseHas('EditorialRecord', ['id' => 'method-'.$case->id.'-v1', 'kind' => 'use-case-method']);
    }
}
