<?php

namespace App\Domain\Amazon;

use App\Models\AmazonSearchBatch;
use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class CacheExpiry
{
    public function expire(?\DateTimeInterface $asOf = null): int
    {
        $now = $asOf ? Carbon::instance($asOf) : now();
        AmazonSearchBatch::where('expiresAt', '<=', $now)->delete();
        $count = 0;
        Product::where('source', 'AMAZON')->where('amazonExpiresAt', '<=', $now)->where('amazonSyncStatus', '<>', 'STALE')->orderBy('id')->chunkById(100, function ($products) use ($now, &$count) {
            foreach ($products as $product) {
                $changed = DB::transaction(function () use ($product, $now) {
                    $current = Product::whereKey($product->id)->where('source', 'AMAZON')->where('amazonExpiresAt', '<=', $now)->where('amazonSyncStatus', '<>', 'STALE')->lockForUpdate()->first();
                    if (! $current) {
                        return false;
                    }$patch = ['price' => null, 'oldPrice' => null, 'rating' => null, 'reviewCount' => null, 'mainImage' => '', 'imageAlt' => '', 'amazonAvailability' => null, 'amazonBrandName' => null, 'estimatedCommissionPerSale' => null, 'amazonOpportunityScore' => null, 'amazonSyncStatus' => 'STALE'];
                    if ($current->amazonTitleManaged) {
                        $patch['title'] = 'Amazon product '.$current->amazonAsin;
                    }$current->forceFill($patch)->save();
                    ProductImage::where('productId', $current->id)->delete();

                    return true;
                });
                if ($changed) {
                    $count++;
                }
            }
        });

        return $count;
    }
}
