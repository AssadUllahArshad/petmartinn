<?php

namespace Tests\Feature;

use App\Domain\Affiliate\AffiliatePolicy;
use App\Domain\Frontend\Presentation;
use App\Domain\Frontend\PublishedCatalog;
use App\Models\AffiliateClick;
use App\Models\Content;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CtaRenderingAuditTest extends TestCase
{
    use DatabaseTransactions;

    public function test_all_110_existing_redirects_match_current_policy_and_preserve_exact_tags_and_history(): void
    {
        $this->assertSame('petsmartinn_laravel_test', DB::selectOne('select current_database() as name')->name);
        $products = Product::where('isDemo', false)->where('source', '<>', 'AMAZON_MOCK')->where('status', 'PUBLISHED')->get();
        $this->assertCount(110, $products);
        $before = AffiliateClick::count();
        $logged = 0;
        foreach ($products as $product) {
            $decision = app(AffiliatePolicy::class)->purchase($product, $products->all());
            $response = $this->get('/go/'.$product->id);
            if ($decision['active']) {
                $response->assertStatus(302)->assertHeader('Location', $product->affiliateUrl);
                $this->assertSame(app(AffiliatePolicy::class)->tags($product->affiliateUrl), app(AffiliatePolicy::class)->tags($response->headers->get('Location')));
                if ($product->trackClicks) {
                    $logged++;
                }
            } else {
                $response->assertNotFound();
            }
        }
        $this->assertSame($before + $logged, AffiliateClick::count());
    }

    private function fixture(bool $held): array
    {
        $article = Content::factory()->create(['type' => 'REVIEW', 'status' => 'PUBLISHED']);
        $product = Product::factory()->create(['status' => 'PUBLISHED', 'merchant' => 'Amazon', 'affiliateUrl' => 'https://www.amazon.com/dp/B000000091?tag=synthetic-test-20', 'research' => (object) ['fullContent' => (object) ['articleId' => $article->id, 'sourceState' => 'SOURCE_COMPLETE_READY_FOR_EDITOR'], 'affiliateControl' => (object) ['disabled' => $held]]]);
        DB::table('ContentProduct')->insert(['contentId' => $article->id, 'productId' => $product->id, 'order' => 0]);
        $frame = app(PublishedCatalog::class)->load();

        return [$product, $article, $frame];
    }

    public function test_held_product_cards_prioritize_the_existing_review_without_unavailable_clutter_or_empty_purchase_wrappers(): void
    {
        [$product,$article,$frame] = $this->fixture(true);
        $html = view('public.product-cards', ['cards' => collect([$product]), 'frame' => $frame, 'present' => app(Presentation::class)])->render();
        $this->assertStringContainsString('Read Review', $html);
        $this->assertStringContainsString('/reviews/'.$article->slug, $html);
        $this->assertStringNotContainsString('A purchasing link for this product is currently unavailable.', $html);
        $this->assertStringNotContainsString('purchase-compact', $html);
        $this->assertStringNotContainsString('purchase-button', $html);
        $this->assertStringNotContainsString('/go/alternative/', $html);
    }

    public function test_eligible_product_cards_retain_the_exact_primary_redirect_and_disclosure(): void
    {
        [$product,$article,$frame] = $this->fixture(false);
        $html = view('public.product-cards', ['cards' => collect([$product]), 'frame' => $frame, 'present' => app(Presentation::class)])->render();
        $this->assertStringContainsString('Check Price on Amazon', $html);
        $this->assertStringContainsString('/go/'.$product->id.'?placement=product-card', $html);
        $this->assertStringContainsString('As an Amazon Associate', $html);
        $this->assertStringContainsString('Read Review', $html);
    }

    public function test_full_held_panels_use_editorial_guidance_not_inventory_claims_or_disabled_buttons(): void
    {
        [$product,$article,$frame] = $this->fixture(true);
        $html = view('public.cta', ['purchaseProduct' => $product, 'compact' => false, 'articleId' => $article->id, 'frame' => $frame])->render();
        $this->assertStringContainsString('Explore the product details and buying considerations below.', $html);
        $this->assertStringNotContainsString('purchase-button', $html);
        $this->assertStringNotContainsString('out of stock', $html);
        $this->assertStringNotContainsString('verification', $html);
    }
}
