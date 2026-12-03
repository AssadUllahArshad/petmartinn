<?php

namespace Tests\Feature;

use App\Domain\Affiliate\AffiliatePolicy;
use App\Domain\Affiliate\AffiliateService;
use App\Domain\Affiliate\MappingSafety;
use App\Domain\Affiliate\OwnerAlignment;
use App\Models\AdminUser;
use App\Models\AffiliateClick;
use App\Models\Content;
use App\Models\EditorialRecord;
use App\Models\EvidenceSource;
use App\Models\Product;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OwnerAffiliateAlignmentTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('petsmartinn_laravel_test', DB::selectOne('select current_database() as name')->name);
    }

    public function test_authorized_batch_aligns_content_preserves_urls_clicks_states_and_is_idempotent(): void
    {
        $owner = AdminUser::factory()->owner()->create();
        $this->actingAs($owner);
        $urls = Product::orderBy('id')->pluck('affiliateUrl', 'id')->all();
        $clicks = AffiliateClick::orderBy('id')->get()->map->getRawOriginal()->all();
        $productStates = Product::orderBy('id')->get()->map(fn ($p) => [$p->id, $p->status, $p->publishedAt?->format('c')])->all();
        $articleStates = Content::orderBy('id')->get()->map(fn ($c) => [$c->id, $c->slug, $c->status, data_get($c->seo, 'noindex'), data_get($c->seo, 'nofollow')])->all();
        $unchanged = Content::findOrFail('phase3b-content-bella-bowl')->getRawOriginal();
        $result = app(OwnerAlignment::class)->apply($owner);
        $this->assertSame(110, $result['processed']);
        $this->assertSame(22, $result['identitiesCorrected']);
        $this->assertSame(102, $result['activeCtas']);
        $this->assertCount(8, $result['unresolved']);
        $this->assertSame($urls, Product::orderBy('id')->pluck('affiliateUrl', 'id')->all());
        $this->assertSame($clicks, AffiliateClick::orderBy('id')->get()->map->getRawOriginal()->all());
        $this->assertSame($productStates, Product::orderBy('id')->get()->map(fn ($p) => [$p->id, $p->status, $p->publishedAt?->format('c')])->all());
        $this->assertSame($articleStates, Content::orderBy('id')->get()->map(fn ($c) => [$c->id, $c->slug, $c->status, data_get($c->seo, 'noindex'), data_get($c->seo, 'nofollow')])->all());
        $this->assertSame($unchanged, Content::findOrFail('phase3b-content-bella-bowl')->getRawOriginal());
        $bed = Product::findOrFail('master-product-catit-fluffy-bed');
        $this->assertStringContainsString('WESTERN HOME', $bed->title);
        $this->assertSame('WESTERN HOME WH', $bed->brand->name);
        $this->assertSame('50695', Product::findOrFail('master-product-catit-airsift-litter-box')->sku);
        $this->assertSame('52075', Product::findOrFail('master-product-catit-vesper-box')->sku);
        $this->assertSame('2026-11-27', EvidenceSource::findOrFail('owner-alignment-source-'.$bed->id)->verifiedAt->format('Y-m-d'));
        $this->assertSame('B08M5J8JMN', $bed->amazonAsin);
        $review = Content::findOrFail('full-review-master-product-catit-fluffy-bed');
        $this->assertStringContainsString('WESTERN HOME', $review->title);
        $body = json_encode($review->blocks);
        $this->assertStringNotContainsString('41882', $body);
        $this->assertStringNotContainsString('60 x 60', $body);
        $this->assertStringNotContainsString('This review covers Catit Fluffy', $body);
        $this->get('/reviews/catit-fluffy-bed-review')->assertOk()->assertSee('WESTERN HOME')->assertSee('/go/'.$bed->id, false);
        $this->get('/reviews/catit-pixi-mio-review')->assertStatus(301);
        $this->get('/sitemap.xml')->assertOk()->assertDontSee('/reviews/catit-pixi-mio-review', false);
        foreach ($result['unresolved'] as $id) {
            $p = Product::findOrFail($id);
            $this->assertFalse(app(AffiliatePolicy::class)->purchase($p)['active']);
            $this->assertNotEmpty(data_get($p->research, 'affiliateControl.ownerAuthorization'));
        }
        $this->assertSame(110, Product::where('research->affiliateControl->ownerAuthorization->batch', 'owner-alignment-20261130')->count());
        $this->assertTrue(EditorialRecord::where('kind', 'product-revisions')->where('data->productId', $bed->id)->exists());
        $peers = Product::where('isDemo', false)->where('source', '<>', 'AMAZON_MOCK')->get();
        $logged = 0;
        $beforeClicks = AffiliateClick::count();
        foreach ($peers as $selection) {
            $decision = app(AffiliatePolicy::class)->purchase($selection, $peers->all());
            $response = $this->get('/go/'.$selection->id);
            if ($decision['active']) {
                $response->assertStatus(302)->assertHeader('Location', $urls[$selection->id]);
                if ($selection->trackClicks) {
                    $logged++;
                }
            } else {
                $response->assertNotFound();
            }
        }
        $this->assertSame($beforeClicks + $logged, AffiliateClick::count());
        $records = EditorialRecord::count();
        $again = app(OwnerAlignment::class)->apply($owner);
        $this->assertSame(0, $again['identitiesCorrected']);
        $this->assertSame($records, EditorialRecord::count());
        $this->assertSame(102, $again['activeCtas']);
    }

    public function test_bulk_authority_is_not_independent_verification_and_cannot_follow_a_changed_identity(): void
    {
        $owner = AdminUser::factory()->owner()->create();
        $this->actingAs($owner);
        app(OwnerAlignment::class)->apply($owner);
        $p = Product::findOrFail('master-product-catit-pixi-mio');
        $this->assertTrue(app(MappingSafety::class)->ownerAuthorizedAligned($p));
        $this->assertFalse(app(MappingSafety::class)->ownerVerified($p));
        $this->assertFalse(data_get($p->research, 'affiliateControl.ownerAuthorization.independentVerificationClaimed'));
        $this->assertSame('B07H8MYGB1', $p->amazonAsin);
        $this->assertSame('B07H8MYGB1', Product::findOrFail('master-product-catit-cabrio-carrier')->amazonAsin);
        $changed = json_decode(json_encode($p->attributesToArray()), true);
        $changed['affiliateUrl'] = 'https://www.amazon.com/dp/B000000081?tag=synthetic-20';
        $this->assertFalse(app(MappingSafety::class)->ownerAuthorizedAligned($changed));
        $this->assertFalse(app(AffiliatePolicy::class)->purchase($changed)['active']);
        $changed = json_decode(json_encode($p->attributesToArray()), true);
        $changed['title'] = 'Unrelated product';
        $this->assertFalse(app(MappingSafety::class)->ownerAuthorizedAligned($changed));
        $this->assertFalse(app(AffiliatePolicy::class)->purchase($changed)['active']);
        app(AffiliateService::class)->verify($p->id, ['affiliateUrl' => $p->affiliateUrl, 'expectedUpdatedAt' => $p->getRawOriginal('updatedAt'), 'disabled' => false, 'replacementApproved' => false, 'trackingChangeApproved' => false, 'verification' => ['state' => 'OWNER_VERIFIED', 'note' => 'Isolated duplicate identity verification, not a real owner decision.', 'destinationTitle' => $p->title, 'checkedVariant' => 'Blue-Gray 41372', 'evidenceUrl' => 'https://example.invalid/test-evidence', 'exactMatchChecked' => true]]);
        $this->assertTrue(app(AffiliatePolicy::class)->purchase($p->fresh())['active']);
    }

    public function test_editor_cannot_apply_and_stale_url_inventory_rolls_back_atomically(): void
    {
        $editor = AdminUser::factory()->create();
        $this->actingAs($editor);
        try {
            app(OwnerAlignment::class)->apply($editor);
            $this->fail('Editor applied owner authority');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
        $owner = AdminUser::factory()->owner()->create();
        $this->actingAs($owner);
        Product::findOrFail('master-product-catit-fluffy-bed')->forceFill(['affiliateUrl' => 'https://example.invalid/new'])->save();
        $before = Product::orderBy('id')->get()->map->getRawOriginal()->all();
        try {
            app(OwnerAlignment::class)->apply($owner);
            $this->fail('Stale inventory was applied');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('authorized URL changed', $e->getMessage());
        }
        $this->assertSame($before, Product::orderBy('id')->get()->map->getRawOriginal()->all());
    }
}
