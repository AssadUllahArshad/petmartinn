<?php

namespace Tests\Feature;

use App\Domain\Affiliate\AffiliatePolicy;
use App\Domain\Affiliate\AffiliateService;
use App\Domain\Affiliate\MappingSafety;
use App\Domain\Frontend\PublishedCatalog;
use App\Livewire\Admin\AffiliateWorkspace;
use App\Models\AdminUser;
use App\Models\AffiliateClick;
use App\Models\Content;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class ConflictPurchasingSafetyTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('petsmartinn_laravel_test', DB::selectOne('select current_database() as name')->name);
    }

    private function payload(Product $product): array
    {
        return ['affiliateUrl' => $product->affiliateUrl, 'expectedUpdatedAt' => $product->getRawOriginal('updatedAt'), 'disabled' => false, 'replacementApproved' => false, 'trackingChangeApproved' => false, 'verification' => ['state' => 'OWNER_VERIFIED', 'note' => 'Isolated test attestation, never an owner library approval.', 'destinationTitle' => $product->title, 'checkedVariant' => 'Synthetic evidence for this model and selected variant', 'evidenceUrl' => 'https://example.invalid/test-evidence', 'exactMatchChecked' => true]];
    }

    public function test_all_recorded_conflicts_are_suppressed_without_writes_and_13_additional_ctas_are_held(): void
    {
        $before = Product::orderBy('id')->get()->map->getRawOriginal()->all();
        $clicks = AffiliateClick::count();
        $this->actingAs(AdminUser::factory()->owner()->create());
        $rows = app(AffiliateService::class)->rows();
        $this->assertSame(110, $rows['total']);
        $this->assertSame(82, $rows['activeCtas']);
        $this->assertSame(28, $rows['unmatched']);
        $conflicts = collect($rows['rows'])->filter(fn ($row) => in_array($row['mapping']['state'], MappingSafety::CONFLICTS, true));
        $this->assertCount(19, $conflicts);
        $frame = app(PublishedCatalog::class)->load();
        foreach ($conflicts as $row) {
            $this->assertFalse($row['purchase']['active'], $row['id']);
            $this->get('/go/'.$row['id'])->assertNotFound();
            $product = Product::findOrFail($row['id']);
            foreach ([true, false] as $compact) {
                $html = view('public.cta', ['purchaseProduct' => $product, 'frame' => $frame, 'compact' => $compact])->render();
                $this->assertStringNotContainsString('purchase-button', $html);
            }
        }
        $this->assertSame($clicks, AffiliateClick::count());
        $this->assertSame($before, Product::orderBy('id')->get()->map->getRawOriginal()->all());
    }

    public function test_legacy_checkbox_and_pending_decisions_cannot_clear_a_seeded_conflict(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $product = Product::findOrFail('master-product-catit-fluffy-bed');
        $before = $product->getRawOriginal();
        $entry = ['affiliateUrl' => $product->affiliateUrl, 'merchant' => $product->merchant, 'amazonAsin' => $product->amazonAsin ?? '', 'buttonText' => $product->buttonText, 'disabled' => false, 'matchConfirmed' => true, 'expectedUpdatedAt' => $product->getRawOriginal('updatedAt')];
        $this->postJson('/api/admin/affiliate-links/'.$product->id, $entry)->assertStatus(400);
        $payload = $this->payload($product);
        $payload['verification']['state'] = 'VERIFICATION_PENDING';
        $this->postJson('/api/admin/affiliate-links/'.$product->id.'/verify', $payload)->assertStatus(400);
        $entry['affiliateUrl'] = 'https://www.amazon.com/dp/B000000081?tag=synthetic-20';
        $entry['replacementApproved'] = true;
        $entry['trackingChangeApproved'] = true;
        $entry['amazonAsin'] = '';
        $this->postJson('/api/admin/affiliate-links/'.$product->id, $entry)->assertStatus(400);
        $this->assertSame($before, $product->fresh()->getRawOriginal());
    }

    public function test_duplicate_asin_correct_mapping_can_be_resolved_independently(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $correct = Product::findOrFail('master-product-catit-cabrio-carrier');
        $wrong = Product::findOrFail('master-product-catit-pixi-mio');
        $wrongBefore = $wrong->getRawOriginal();
        $policy = app(AffiliatePolicy::class);
        $this->assertSame($policy->asin($correct->affiliateUrl), $policy->asin($wrong->affiliateUrl));
        $this->assertFalse($policy->purchase($correct, [$wrong])['active']);
        app(AffiliateService::class)->verify($correct->id, $this->payload($correct));
        $this->assertTrue($policy->purchase($correct->fresh(), [$wrong])['active']);
        $this->assertFalse($policy->purchase($wrong, [$correct->fresh()])['active']);
        $this->assertSame($wrongBefore, $wrong->fresh()->getRawOriginal());
        $this->assertSame($correct->affiliateUrl, $correct->fresh()->affiliateUrl);
        $this->assertSame($correct->amazonAsin, $correct->fresh()->amazonAsin);
    }

    public function test_explicit_verification_is_bound_to_exact_product_url_and_evidence(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $product = Product::findOrFail('master-product-catit-fluffy-bed');
        $payload = $this->payload($product);
        $payload['verification']['evidenceUrl'] = '';
        $this->postJson('/api/admin/affiliate-links/'.$product->id.'/verify', $payload)->assertStatus(400);
        app(AffiliateService::class)->verify($product->id, $this->payload($product));
        $product = $product->fresh();
        $policy = app(AffiliatePolicy::class);
        $this->assertTrue($policy->purchase($product)['active']);
        foreach (['productId', 'url', 'evidenceUrl', 'verifiedBy'] as $field) {
            $copy = json_decode(json_encode($product->attributesToArray(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
            data_set($copy, 'research.affiliateControl.verification.'.$field, '');
            $this->assertFalse($policy->purchase($copy)['active'], $field);
        }
        $this->assertSame('OWNER_VERIFIED', app(AffiliateService::class)->mapping($product)['state']);
    }

    public function test_pending_state_does_not_erase_a_future_owner_recorded_conflict(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        foreach (MappingSafety::CONFLICTS as $state) {
            $product = Product::factory()->create(['merchant' => 'Amazon', 'affiliateUrl' => 'https://www.amazon.com/dp/B000000083?tag=synthetic-20']);
            $payload = $this->payload($product);
            $payload['verification']['state'] = $state;
            $payload['disabled'] = true;
            app(AffiliateService::class)->verify($product->id, $payload);
            $product = $product->fresh();
            $payload = $this->payload($product);
            $payload['verification']['state'] = 'VERIFICATION_PENDING';
            $payload['disabled'] = true;
            app(AffiliateService::class)->verify($product->id, $payload);
            $product = $product->fresh();
            $this->assertSame($state, app(MappingSafety::class)->conflict($product));
            $entry = ['affiliateUrl' => $product->affiliateUrl, 'merchant' => $product->merchant, 'amazonAsin' => '', 'buttonText' => 'Check on Amazon', 'disabled' => false, 'matchConfirmed' => true, 'expectedUpdatedAt' => $product->getRawOriginal('updatedAt')];
            $this->postJson('/api/admin/affiliate-links/'.$product->id, $entry)->assertStatus(400);
            app(AffiliateService::class)->verify($product->id, $this->payload($product));
            $this->assertTrue(app(AffiliatePolicy::class)->purchase($product->fresh())['active']);
        }
    }

    public function test_article_override_cannot_bypass_unresolved_primary_conflict(): void
    {
        $product = Product::findOrFail('master-product-catit-fluffy-bed');
        $article = Content::factory()->create(['type' => 'REVIEW', 'status' => 'PUBLISHED', 'blocks' => [(object) ['type' => 'product', 'productId' => $product->id, 'affiliateUrl' => 'https://www.amazon.com/dp/B000000082?tag=synthetic-20']]]);
        DB::table('ContentProduct')->insert(['contentId' => $article->id, 'productId' => $product->id, 'order' => 0]);
        $before = AffiliateClick::count();
        $this->get('/go/'.$product->id.'?article='.$article->id.'&primaryAffiliateUrl=ignored')->assertNotFound();
        $copy = json_decode(json_encode($product->attributesToArray(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $copy['primaryAffiliateUrl'] = $product->affiliateUrl;
        $copy['affiliateUrl'] = $article->blocks[0]->affiliateUrl;
        $this->assertFalse(app(AffiliatePolicy::class)->purchase($copy)['active']);
        $this->assertSame($before, AffiliateClick::count());
    }

    public function test_owner_workflow_holds_without_replacement_and_editor_cannot_clear_conflict(): void
    {
        $product = Product::findOrFail('master-product-catit-fluffy-bed');
        $original = $product->getRawOriginal();
        $this->actingAs(AdminUser::factory()->create())->postJson('/api/admin/affiliate-links/'.$product->id.'/verify', $this->payload($product))->assertForbidden();
        Livewire::actingAs(AdminUser::factory()->owner()->create())->test(AffiliateWorkspace::class)
            ->call('select', $product->id)->assertSee('Purchasing safety: REVIEW_REQUIRED')
            ->call('holdCurrent')->assertHasNoErrors()->assertSet('disabled', true);
        $held = $product->fresh();
        $this->assertSame($original['affiliateUrl'], $held->affiliateUrl);
        $this->assertSame($original['seo'], $held->getRawOriginal('seo'));
        $this->assertSame($original['status'], $held->status);
        $this->assertTrue($held->research->affiliateControl->disabled);
        $this->assertFalse(app(AffiliatePolicy::class)->purchase($held)['active']);
    }
}
