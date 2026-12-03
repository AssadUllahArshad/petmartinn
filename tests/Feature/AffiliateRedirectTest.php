<?php

namespace Tests\Feature;

use App\Models\AffiliateClick;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class AffiliateRedirectTest extends TestCase
{
    use DatabaseTransactions;

    public function test_exact_location_and_private_click_attribution_preserve_existing_history(): void
    {
        $before = AffiliateClick::count();
        $url = 'https://www.amazon.com/dp/B0ZZZZZZZ1?tag=original-20&tag=second-20&path=%2F&x=a,b';
        $p = Product::factory()->create(['status' => 'PUBLISHED', 'affiliateUrl' => $url, 'merchant' => 'Amazon', 'trackClicks' => true]);
        $this->withHeaders(['Referer' => 'https://referrer.invalid/private/path?secret=never-store', 'User-Agent' => 'Mobile iPhone'])->get('/go/'.$p->id.'?source=%2Fdogs%3Fprivate%3Dsecret&utm_source=campaign-source')->assertStatus(302)->assertHeader('Location', $url)->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertSame($before + 1, AffiliateClick::count());
        $click = AffiliateClick::where('productId', $p->id)->firstOrFail();
        $this->assertSame('referrer.invalid', $click->referrer);
        $this->assertSame('/dogs', $click->sourcePage);
        $this->assertSame('mobile', $click->device);
        $this->assertSame('campaign-source', $click->utmSource);
    }

    public function test_held_unpublished_and_looping_destinations_never_redirect(): void
    {
        $p = Product::factory()->create(['affiliateUrl' => 'https://example.invalid/product', 'merchant' => 'Other']);
        $this->get('/go/'.$p->id)->assertNotFound();
        $p->forceFill(['status' => 'PUBLISHED', 'research' => (object) ['affiliateControl' => (object) ['disabled' => true]]])->save();
        $this->get('/go/'.$p->id)->assertNotFound();
        $p->forceFill(['affiliateUrl' => 'https://petsmartinn.com/go/another', 'research' => (object) []])->save();
        $this->get('/go/'.$p->id)->assertStatus(400);
        $this->assertDatabaseMissing('AffiliateClick', ['productId' => $p->id]);
    }

    public function test_query_arrays_are_ignored_and_tracking_opt_out_is_honored(): void
    {
        $p = Product::factory()->create(['status' => 'PUBLISHED', 'affiliateUrl' => 'https://example.invalid/product', 'merchant' => 'Other', 'trackClicks' => false]);
        $this->get('/go/'.$p->id.'?article[]=bad&source[]=bad&campaign[]=bad')->assertStatus(302);
        $this->assertDatabaseMissing('AffiliateClick', ['productId' => $p->id]);
    }
}
