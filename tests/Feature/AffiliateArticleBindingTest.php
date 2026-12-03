<?php

namespace Tests\Feature;

use App\Domain\Affiliate\AffiliateService;
use App\Models\AdminUser;
use App\Models\Content;
use App\Models\EditorialRecord;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class AffiliateArticleBindingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_editor_cannot_smuggle_a_cross_product_destination_through_article_blocks(): void
    {
        $this->actingAs(AdminUser::factory()->create());
        $a = Product::factory()->create(['affiliateUrl' => 'https://example.invalid/a']);
        $b = Product::factory()->create(['affiliateUrl' => 'https://example.invalid/b']);
        $payload = ['title' => 'Bound article fixture', 'slug' => 'bound-article-fixture', 'blocks' => [['type' => 'product', 'productId' => $a->id, 'affiliateUrl' => $b->affiliateUrl]]];
        $this->postJson('/api/admin/blog', $payload)->assertStatus(400);
        $payload['blocks'][0]['affiliateUrl'] = $a->affiliateUrl;
        $this->postJson('/api/admin/blog', $payload)->assertOk();
    }

    public function test_owner_replacement_updates_only_exact_bound_references_and_retains_revision_history(): void
    {
        $this->actingAs($owner = AdminUser::factory()->owner()->create());
        $old = 'https://example.invalid/a?tag=one&tag=two';
        $new = 'https://example.invalid/new-a?tag=one&tag=two';
        $p = Product::factory()->create(['affiliateUrl' => $old, 'merchant' => 'Other']);
        $other = Product::factory()->create(['affiliateUrl' => $old, 'merchant' => 'Other']);
        $c = Content::factory()->create(['blocks' => [(object) ['type' => 'product', 'productId' => $p->id, 'affiliateUrl' => $old, 'unknown' => (object) []], (object) ['type' => 'product', 'productId' => $other->id, 'affiliateUrl' => $old], (object) ['type' => 'paragraph', 'text' => 'Keep the editorial text.']]]);
        $independent = Content::factory()->create(['blocks' => [(object) ['type' => 'product', 'productId' => $p->id, 'affiliateUrl' => 'https://example.invalid/independent-approved-reference']]]);
        app(AffiliateService::class)->verify($p->id, ['affiliateUrl' => $new, 'expectedUpdatedAt' => $p->getRawOriginal('updatedAt'), 'disabled' => false, 'replacementApproved' => true, 'trackingChangeApproved' => false, 'verification' => ['state' => 'OWNER_VERIFIED', 'note' => 'Verified exact synthetic fixture model', 'destinationTitle' => $p->title, 'checkedVariant' => 'Documented fixture variant', 'evidenceUrl' => 'https://example.invalid/evidence', 'exactMatchChecked' => true]]);
        $fresh = $c->fresh();
        $this->assertSame($new, $fresh->blocks[0]->affiliateUrl);
        $this->assertInstanceOf(\stdClass::class, $fresh->blocks[0]->unknown);
        $this->assertSame($old, $fresh->blocks[1]->affiliateUrl);
        $this->assertSame('Keep the editorial text.', $fresh->blocks[2]->text);
        $this->assertSame('https://example.invalid/independent-approved-reference', $independent->fresh()->blocks[0]->affiliateUrl);
        $revision = EditorialRecord::where('kind', 'article-revisions')->where('data->contentId', $c->id)->firstOrFail();
        $this->assertSame($old, $revision->data->snapshot->blocks[0]->affiliateUrl);
        $this->assertDatabaseHas('AuditLog', ['adminId' => $owner->id, 'entityId' => $c->id, 'action' => 'affiliate_reference_updated']);
    }
}
