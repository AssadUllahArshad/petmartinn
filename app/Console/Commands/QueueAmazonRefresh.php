<?php

namespace App\Console\Commands;

use App\Jobs\RefreshAmazonProducts;
use App\Models\AdminUser;
use App\Models\Product;
use Illuminate\Console\Command;

class QueueAmazonRefresh extends Command
{
    protected $signature = 'amazon:queue-refresh {--admin= : Existing active owner account authorizing refresh}';

    protected $description = 'Queue eligible Amazon imports for refresh only when scheduled refresh is explicitly enabled';

    public function handle(): int
    {
        if (config('amazon.scheduled_refresh_enabled') !== true) {
            $this->components->info('Scheduled Amazon refresh is disabled.');

            return self::SUCCESS;
        }$id = $this->option('admin') ?: config('amazon.sync_admin_id');
        $owner = is_string($id) ? AdminUser::find($id) : null;
        if (! $owner || ! $owner->active || $owner->role !== 'OWNER') {
            $this->components->error('Configure an existing active owner for scheduled Amazon refresh.');

            return self::FAILURE;
        }$mock = config('amazon.mock') === true;
        $marketplace = config('amazon.marketplace');
        $queued = 0;
        Product::where('source', $mock ? 'AMAZON_MOCK' : 'AMAZON')->where('amazonMarketplace', $marketplace)->whereNotNull('amazonAsin')->where(function ($q) {
            $q->whereNull('amazonLastSyncAt')->orWhere('amazonLastSyncAt', '<=', now()->subHours(12));
        })->orderBy('id')->chunkById(10, function ($products) use ($owner, $mock, $marketplace, &$queued) {
            RefreshAmazonProducts::dispatch($products->pluck('id')->all(), $owner->id, $marketplace, $mock);
            $queued += $products->count();
        });
        $this->components->info($queued.' imports selected for queued refresh.');

        return self::SUCCESS;
    }
}
