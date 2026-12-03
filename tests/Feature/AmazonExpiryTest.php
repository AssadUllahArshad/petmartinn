<?php

namespace Tests\Feature;

use App\Domain\Amazon\CacheExpiry;
use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class AmazonExpiryTest extends TestCase
{
    use DatabaseTransactions;

    public function test_expiry_removes_only_retained_amazon_fields_and_preserves_editorial_and_affiliate_data(): void
    {
        $url = 'https://www.amazon.com/dp/B0ZZZZZZZ1?tag=keep-20&tag=second-20';
        $research = (object) ['affiliateControl' => (object) ['disabled' => true, 'verificationHistory' => [(object) ['note' => 'Historical owner decision']]]];
        $p = Product::factory()->create(['source' => 'AMAZON', 'amazonAsin' => 'B0ZZZZZZZ1', 'amazonTitleManaged' => true, 'amazonSyncStatus' => 'SYNCED', 'amazonExpiresAt' => now()->subMinute(), 'price' => 42, 'rating' => 4.5, 'reviewCount' => 20, 'mainImage' => 'https://m.media-amazon.com/old.jpg', 'affiliateUrl' => $url, 'editorialSummary' => 'Preserve this judgment', 'research' => $research]);
        $image = new ProductImage;
        $image->forceFill(['productId' => $p->id, 'url' => $p->mainImage, 'alt' => 'Retained API photo'])->save();
        $manual = Product::factory()->create(['price' => 12, 'mainImage' => '/uploads/owner-image.webp']);
        $this->assertSame(1, app(CacheExpiry::class)->expire());
        $fresh = $p->fresh();
        $this->assertNull($fresh->price);
        $this->assertNull($fresh->rating);
        $this->assertSame('', $fresh->mainImage);
        $this->assertSame('Amazon product B0ZZZZZZZ1', $fresh->title);
        $this->assertSame($url, $fresh->affiliateUrl);
        $this->assertSame('Preserve this judgment', $fresh->editorialSummary);
        $this->assertTrue($fresh->research->affiliateControl->disabled);
        $this->assertSame('Historical owner decision', $fresh->research->affiliateControl->verificationHistory[0]->note);
        $this->assertDatabaseMissing('ProductImage', ['id' => $image->id]);
        $this->assertSame('12.00', $manual->fresh()->price);
        $this->assertSame(0, app(CacheExpiry::class)->expire());
    }

    public function test_current_and_mock_data_are_not_expired_and_manual_titles_remain(): void
    {
        $current = Product::factory()->create(['source' => 'AMAZON', 'amazonSyncStatus' => 'SYNCED', 'amazonExpiresAt' => now()->addHour(), 'price' => 20]);
        $mock = Product::factory()->create(['source' => 'AMAZON_MOCK', 'amazonSyncStatus' => 'MOCK_SYNCED', 'amazonExpiresAt' => now()->subHour(), 'price' => 30]);
        $manualTitle = Product::factory()->create(['source' => 'AMAZON', 'amazonSyncStatus' => 'SYNCED', 'amazonExpiresAt' => now()->subHour(), 'amazonTitleManaged' => false]);
        app(CacheExpiry::class)->expire();
        $this->assertSame('20.00', $current->fresh()->price);
        $this->assertSame('30.00', $mock->fresh()->price);
        $this->assertSame($manualTitle->title, $manualTitle->fresh()->title);
    }
}
