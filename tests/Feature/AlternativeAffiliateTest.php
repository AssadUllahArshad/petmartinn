<?php

namespace Tests\Feature;

use App\Domain\Affiliate\AlternativeService;
use App\Livewire\Admin\AffiliateWorkspace;
use App\Livewire\Admin\AlternativeProducts;
use App\Models\AdminUser;
use App\Models\AffiliateClick;
use App\Models\AuditLog;
use App\Models\Content;
use App\Models\EditorialRecord;
use App\Models\Media;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AlternativeAffiliateTest extends TestCase
{
    use DatabaseTransactions;

    private function verified(): array
    {
        return [...app(AlternativeService::class)->defaults(), 'name' => 'Synthetic alternative bed', 'brand' => 'Bedsure', 'model' => 'TEST-ONLY-MODEL', 'asin' => 'B000000071', 'affiliateUrl' => 'https://www.amazon.com/dp/B000000071?tag=synthetic-20&x=%2f+X&tag=second-test-20#frag%2f', 'reason' => 'Synthetic decision example: a separately identified alternative, not the reviewed Catit bed.', 'verificationStatus' => 'OWNER_VERIFIED', 'verificationReference' => 'https://example.invalid/test-source', 'verificationNote' => 'Isolated test fixture evidence only; exact model and selected variant checked.', 'exactMatchChecked' => true, 'ownerApproved' => true, 'enabled' => true];
    }

    private function review(Product $product): Content
    {
        $article = Content::factory()->create(['type' => 'REVIEW', 'status' => 'PUBLISHED', 'blocks' => [(object) ['type' => 'paragraph', 'text' => 'A review of the original product, with no assumed alternative specifications.']], 'seo' => (object) ['noindex' => true]]);
        DB::table('ContentProduct')->insert(['contentId' => $article->id, 'productId' => $product->id, 'order' => 0]);

        return $article;
    }

    public function test_catit_bedsure_proposal_has_no_invented_identity_or_active_link(): void
    {
        $owner = AdminUser::factory()->owner()->create();
        $product = Product::findOrFail('master-product-catit-fluffy-bed');
        $original = $product->getRawOriginal();
        $component = Livewire::actingAs($owner)->test(AlternativeProducts::class, ['productId' => $product->id])->call('proposeBedsure')->assertSet('form.brand', 'Bedsure')->assertSet('form.asin', '')->assertSet('form.model', '')->assertSet('form.affiliateUrl', '')->assertSet('form.mediaId', '')->assertSet('form.ownerApproved', false)->assertSet('form.enabled', false)->call('saveAlternative')->assertHasNoErrors();
        $record = EditorialRecord::where('kind', AlternativeService::KIND)->where('data->productId', $product->id)->latest('updatedAt')->firstOrFail();
        $this->assertFalse(app(AlternativeService::class)->eligible($record));
        $this->assertSame($original, $product->fresh()->getRawOriginal());
    }

    public function test_owner_only_gate_scoped_ids_stale_edits_and_required_evidence(): void
    {
        $product = Product::factory()->create();
        Livewire::actingAs(AdminUser::factory()->create())->test(AlternativeProducts::class, ['productId' => $product->id])->call('saveAlternative')->assertForbidden();
        $this->actingAs(AdminUser::factory()->owner()->create());
        $invalid = $this->verified();
        $invalid['verificationReference'] = '';
        try {
            app(AlternativeService::class)->save($product->id, null, '', $invalid);
            $this->fail('Missing evidence accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('verificationReference', $e->errors());
        }
        $invalid = $this->verified();
        $invalid['verificationStatus'] = 'PENDING';
        try {
            app(AlternativeService::class)->save($product->id, null, '', $invalid);
            $this->fail('Pending approval accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('verificationStatus', $e->errors());
        }
        $record = app(AlternativeService::class)->save($product->id, null, '', $this->verified());
        Livewire::test(AlternativeProducts::class, ['productId' => Product::factory()->create()->id])->call('selectAlternative', $record->id)->assertNotFound();
        try {
            app(AlternativeService::class)->save($product->id, $record->id, '2000-01-01', $this->verified());
            $this->fail('Stale alternative edit accepted');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
    }

    public function test_separate_cta_exact_redirect_and_clicks_do_not_mutate_review_schema_or_primary_history(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $product = Product::factory()->create(['title' => 'Catit Fluffy Bed synthetic subject', 'status' => 'PUBLISHED', 'affiliateUrl' => 'https://www.amazon.com/dp/B000000070?tag=primary-test-20', 'research' => (object) ['affiliateControl' => (object) ['disabled' => true]]]);
        $article = $this->review($product);
        $path = '/reviews/'.$article->slug;
        $originalProduct = $product->fresh()->getRawOriginal();
        $originalArticle = $article->fresh()->getRawOriginal();
        $primaryClicks = AffiliateClick::count();
        $before = $this->get($path)->assertOk()->getContent();
        $record = app(AlternativeService::class)->save($product->id, null, '', $this->verified());
        $after = $this->get($path)->assertOk()->assertSee('Alternative Products on Amazon')->assertSee('Check Alternative on Amazon')->assertSee('not the original reviewed product')->assertSee('As an Amazon Associate')->assertDontSee('/go/'.$product->id, false)->getContent();
        preg_match_all('~<script[^>]*type="application/ld\\+json"[^>]*>(.*?)</script>~s', $before, $beforeSchema);
        preg_match_all('~<script[^>]*type="application/ld\\+json"[^>]*>(.*?)</script>~s', $after, $afterSchema);
        $this->assertSame($beforeSchema[1], $afterSchema[1]);
        $this->assertStringNotContainsString('B000000071', implode('', $afterSchema[1]));
        $route = route('affiliate.alternative.redirect', ['alternativeId' => $record->id, 'articleId' => $article->id], false);
        $this->get($route.'?url=https://evil.invalid')->assertStatus(302)->assertHeader('Location', $this->verified()['affiliateUrl'])->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertSame($primaryClicks, AffiliateClick::count());
        $event = EditorialRecord::where('kind', AlternativeService::CLICK_KIND)->where('data->alternativeId', $record->id)->firstOrFail();
        $this->assertSame($article->id, data_get($event->data, 'articleId'));
        $this->assertSame($this->verified()['affiliateUrl'], data_get($event->data, 'destination'));
        app(AlternativeService::class)->disable($product->id, $record->id);
        $this->get($route)->assertNotFound();
        $this->get($path)->assertOk()->assertDontSee('Alternative Products on Amazon');
        $this->assertSame($originalProduct, $product->fresh()->getRawOriginal());
        $this->assertSame($originalArticle, $article->fresh()->getRawOriginal());
        $audit = AuditLog::where('entityId', $record->id)->where('action', 'affiliate_alternative_saved')->firstOrFail();
        $this->assertSame($this->verified()['affiliateUrl'], json_decode($audit->detail, true)['next']['affiliateUrl']);
    }

    public function test_unverified_draft_unrelated_and_tampered_records_never_redirect(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $product = Product::factory()->create(['status' => 'PUBLISHED']);
        $article = $this->review($product);
        $record = app(AlternativeService::class)->save($product->id, null, '', [...app(AlternativeService::class)->defaults(), 'name' => 'Pending Bedsure proposal', 'brand' => 'Bedsure']);
        $route = route('affiliate.alternative.redirect', [$record->id, $article->id], false);
        $this->get($route)->assertNotFound();
        $record = app(AlternativeService::class)->save($product->id, $record->id, $record->getRawOriginal('updatedAt'), $this->verified());
        $this->get(route('affiliate.alternative.redirect', [$record->id, Content::factory()->create()->id], false))->assertNotFound();
        $other = $this->review(Product::factory()->create(['status' => 'PUBLISHED']));
        $this->get(route('affiliate.alternative.redirect', [$record->id, $other->id], false))->assertNotFound();
        $data = $record->data;
        $data->affiliateUrl = 'https://www.amazon.com/dp/B000000072?tag=changed-test-20';
        $record->forceFill(['data' => $data])->save();
        $this->get($route)->assertNotFound();
        $this->assertDatabaseMissing('EditorialRecord', ['kind' => AlternativeService::CLICK_KIND, 'data->alternativeId' => $record->id]);
    }

    public function test_foreign_marketplace_mismatched_asin_credentials_and_script_urls_are_rejected(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $p = Product::factory()->create();
        foreach (['https://www.amazon.co.uk/dp/B000000071?tag=test-21', 'https://www.amazon.com/dp/B000000072?tag=test-20', 'https://www.amazon.com.evil.invalid/dp/B000000071?tag=test-20', 'https://user:pass@amazon.com/dp/B000000071?tag=test-20', 'javascript:alert(1)'] as $url) {
            try {
                app(AlternativeService::class)->save($p->id, null, '', [...$this->verified(), 'affiliateUrl' => $url]);
                $this->fail('Invalid mapping accepted');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('affiliateUrl', $e->errors());
            }
        }
    }

    public function test_image_rights_are_required_and_alternative_text_is_escaped(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $p = Product::factory()->create(['status' => 'PUBLISHED']);
        $article = $this->review($p);
        $media = new Media;
        $media->forceFill(['filename' => 'synthetic.webp', 'url' => '/images/synthetic-test.webp', 'storageKey' => 'synthetic-test.webp', 'mimeType' => 'image/webp', 'width' => 30, 'height' => 30, 'bytes' => 100])->save();
        $input = [...$this->verified(), 'mediaId' => $media->id, 'name' => 'Bedsure <script>unsafe()</script>'];
        try {
            app(AlternativeService::class)->save($p->id, null, '', $input);
            $this->fail('Unlicensed image accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('imageRightsReference', $e->errors());
        }
        $record = app(AlternativeService::class)->save($p->id, null, '', [...$input, 'imageRights' => 'LICENSED', 'imageRightsReference' => 'https://example.invalid/test-license', 'imageRightsNotes' => 'Synthetic license evidence fixture only.']);
        $this->get('/reviews/'.$article->slug)->assertOk()->assertSee('Bedsure &lt;script&gt;', false)->assertDontSee('<script>unsafe()</script>', false)->assertSee('/images/synthetic-test.webp');
        $this->assertTrue(app(AlternativeService::class)->eligible($record));
        $media->forceFill(['url' => '/images/different-test.webp'])->save();
        $this->assertFalse(app(AlternativeService::class)->eligible($record->fresh()));
    }

    public function test_hold_only_keeps_bad_url_and_old_verification_evidence_and_field_errors_are_local(): void
    {
        $owner = AdminUser::factory()->owner()->create();
        $this->actingAs($owner);
        $evidence = (object) ['state' => 'WRONG_PRODUCT', 'url' => 'not-a-url', 'note' => 'Original retained verification evidence'];
        $p = Product::factory()->create(['affiliateUrl' => 'not-a-url', 'research' => (object) ['affiliateControl' => (object) ['verification' => $evidence]]]);
        Livewire::test(AffiliateWorkspace::class)->call('select', $p->id)->call('holdCurrent')->assertHasNoErrors();
        $this->assertSame('not-a-url', $p->fresh()->affiliateUrl);
        $this->assertEquals($evidence, $p->fresh()->research->affiliateControl->verification);
        $this->assertTrue($p->fresh()->research->affiliateControl->disabled);
        $component = Livewire::test(AffiliateWorkspace::class)->call('select', Product::factory()->create()->id)->call('decisionTemplate', 'UNAVAILABLE')->assertSet('disabled', true)->assertSet('verification.state', 'VERIFICATION_PENDING');
        $component->set('verification.note', '')->call('save')->assertHasErrors(['verification.note']);
    }

    public function test_replacement_and_tracking_errors_appear_beside_their_approval_fields(): void
    {
        $owner = AdminUser::factory()->owner()->create();
        $product = Product::factory()->create(['merchant' => 'Amazon', 'affiliateUrl' => 'https://www.amazon.com/dp/B000000070?tag=original-test-20']);
        $component = Livewire::actingAs($owner)->test(AffiliateWorkspace::class)->call('select', $product->id)
            ->set('affiliateUrl', 'https://www.amazon.com/dp/B000000071?tag=changed-test-20')->set('disabled', true)->set('verification.note', 'Synthetic pending replacement for field validation.')
            ->call('save')->assertHasErrors(['replacementApproved']);
        $component->set('replacementApproved', true)->call('save')->assertHasErrors(['trackingChangeApproved']);
        $this->assertSame($product->affiliateUrl, $product->fresh()->affiliateUrl);
    }
}
