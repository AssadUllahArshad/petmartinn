<?php

namespace Tests\Feature;

use App\Domain\Evidence\CanonicalProductTruth;
use App\Domain\Evidence\TruthPolicy;
use App\Domain\SchemaAffiliate\CommercialService;
use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\EditorialRecord;
use App\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class CommercialServiceTest extends TestCase
{
    use DatabaseTransactions;

    public function test_existing_disclosure_and_all_product_commercial_contexts_match_source(): void
    {
        $path = base_path('.runtime/commercial-source.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private commercial source fixture absent');
        }
        $fixture = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $this->travelTo(CarbonImmutable::parse($fixture['asOf']));
        $service = app(CommercialService::class);
        $disclosure = $service->disclosurePolicy();
        $this->assertSame($fixture['disclosure'], $disclosure);
        foreach ($fixture['contexts'] as $row) {
            $product = Product::findOrFail($row['product_id']);
            $truth = $product->isDemo ? null : app(CanonicalProductTruth::class)->get($product->id);
            $actual = $service->productCommercialContext($product, $truth['readiness']['facts'] ?? [], $product->research, $disclosure);
            $this->assertSame(app(TruthPolicy::class)->canonical($row['context']), app(TruthPolicy::class)->canonical($actual), $product->id);
        }
    }

    public function test_disclosure_requires_matching_owner_audit_text_time_and_scope(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-28T12:00:00.000Z'));
        $owner = AdminUser::where('role', 'OWNER')->where('active', true)->firstOrFail();
        $record = EditorialRecord::forceCreate(['kind' => 'affiliate-disclosure-policy', 'title' => 'Synthetic disclosure proof', 'data' => (object) ['text' => 'Synthetic disclosure only for policy testing.', 'status' => 'DISCLOSURE_APPROVED', 'approvedAt' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'), 'scope' => 'GLOBAL_AND_CTA']]);
        $service = app(CommercialService::class);
        $this->assertTrue($service->disclosurePolicy()['owner_approval_required']);
        $audit = AuditLog::forceCreate(['adminId' => $owner->id, 'action' => 'DISCLOSURE_OWNER_APPROVED', 'entity' => 'affiliate-disclosure-policy', 'entityId' => $record->id, 'detail' => hash('sha256', data_get($record->data, 'text')), 'createdAt' => now()]);
        $approved = $service->disclosurePolicy();
        $this->assertSame($record->id, $approved['approval_id']);
        $this->assertSame($owner->id, $approved['owner_id']);
        $this->assertFalse($approved['owner_approval_required']);
        $audit->detail = hash('sha256', 'other text');
        $audit->save();
        $this->assertTrue($service->disclosurePolicy()['owner_approval_required']);
        $audit->detail = hash('sha256', data_get($record->data, 'text'));
        $audit->createdAt = now()->subSecond();
        $audit->save();
        $this->assertTrue($service->disclosurePolicy()['owner_approval_required']);
        $audit->createdAt = now();
        $audit->save();
        $record->data = (object) [...(array) $record->data, 'scope' => 'NONE'];
        $record->save();
        $this->assertTrue($service->disclosurePolicy()['owner_approval_required']);
    }
}
