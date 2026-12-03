<?php

namespace Tests\Feature;

use App\Jobs\RefreshAmazonProducts;
use App\Models\AdminUser;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class AmazonScheduledRefreshTest extends TestCase
{
    use DatabaseTransactions;

    public function test_scheduler_is_disabled_until_operator_opt_in_and_an_existing_owner_is_required(): void
    {
        Bus::fake();
        config(['amazon.scheduled_refresh_enabled' => false]);
        $this->artisan('amazon:queue-refresh')->assertSuccessful();
        Bus::assertNothingDispatched();
        config(['amazon.scheduled_refresh_enabled' => true, 'amazon.sync_admin_id' => AdminUser::factory()->create()->id]);
        $this->artisan('amazon:queue-refresh')->assertFailed();
        Bus::assertNothingDispatched();
    }

    public function test_only_due_products_in_the_authorized_mode_and_marketplace_are_queued(): void
    {
        Bus::fake();
        $owner = AdminUser::factory()->owner()->create();
        config(['amazon.scheduled_refresh_enabled' => true, 'amazon.sync_admin_id' => $owner->id, 'amazon.mock' => false, 'amazon.marketplace' => 'www.amazon.com']);
        $due = Product::factory()->create(['source' => 'AMAZON', 'amazonAsin' => 'B0ZZZZZZZ1', 'amazonMarketplace' => 'www.amazon.com', 'amazonLastSyncAt' => now()->subHours(13)]);
        Product::factory()->create(['source' => 'AMAZON', 'amazonAsin' => 'B0ZZZZZZZ2', 'amazonMarketplace' => 'www.amazon.com', 'amazonLastSyncAt' => now()]);
        Product::factory()->create(['source' => 'AMAZON_MOCK', 'amazonAsin' => 'MOCK000001', 'amazonMarketplace' => 'www.amazon.com', 'amazonLastSyncAt' => now()->subDay()]);
        $this->artisan('amazon:queue-refresh')->assertSuccessful();
        Bus::assertDispatched(RefreshAmazonProducts::class, fn ($job) => $job->productIds === [$due->id] && $job->adminId === $owner->id && ! $job->mock);
        Bus::assertDispatchedTimes(RefreshAmazonProducts::class, 1);
    }
}
