<?php

namespace Tests\Feature;

use App\Domain\Affiliate\AffiliateService;
use App\Models\AdminUser;
use App\Models\Content;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AffiliatePublicRefreshTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_new_hold_immediately_removes_public_purchasing_links_without_a_build_or_cache_clear(): void
    {
        $owner = AdminUser::factory()->owner()->create();
        $p = Product::factory()->create(['status' => 'PUBLISHED', 'merchant' => 'Other', 'affiliateUrl' => 'https://example.invalid/exact-product']);
        $c = Content::factory()->create(['status' => 'PUBLISHED', 'slug' => 'migration-public-refresh', 'production' => (object) ['fullContent' => (object) ['scope' => 'ARTICLE', 'canonicalPath' => '/blog/migration-public-refresh']], 'blocks' => [(object) ['type' => 'paragraph', 'text' => 'Persisted fixture article']]]);
        DB::table('ContentProduct')->insert(['contentId' => $c->id, 'productId' => $p->id, 'order' => 0]);
        $this->get('/blog/migration-public-refresh')->assertOk()->assertSee('/go/'.$p->id, false);
        $this->actingAs($owner);
        app(AffiliateService::class)->verify($p->id, ['affiliateUrl' => $p->affiliateUrl, 'expectedUpdatedAt' => $p->getRawOriginal('updatedAt'), 'disabled' => false, 'replacementApproved' => false, 'trackingChangeApproved' => false, 'verification' => ['state' => 'WRONG_VARIANT', 'note' => 'Synthetic exact variant mismatch', 'destinationTitle' => 'Different variant', 'checkedVariant' => 'Wrong size', 'evidenceUrl' => 'https://example.invalid/evidence', 'exactMatchChecked' => false]]);
        $this->get('/blog/migration-public-refresh')->assertOk()->assertDontSee('/go/'.$p->id, false)->assertSee('Explore the product details and buying considerations below.');
        $this->get('/go/'.$p->id)->assertNotFound();
    }
}
