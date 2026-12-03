<?php

namespace Tests\Feature;

use App\Domain\Admin\SourceSnapshot;
use App\Domain\Evidence\PublicProductService;
use App\Domain\Evidence\TruthPolicy;
use App\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class PublicProductProjectionTest extends TestCase
{
    use DatabaseTransactions;

    public function test_all_sanitized_products_and_verified_snapshots_match_source_without_changing_urls(): void
    {
        $path = base_path('.runtime/public-product-source.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private source product projection fixture absent');
        }
        $fixture = json_decode(file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
        $this->travelTo(CarbonImmutable::parse($fixture->asOf));
        foreach ($fixture->expected as $row) {
            $product = Product::findOrFail($row->id);
            $before = $product->getRawOriginal('affiliateUrl');
            $projection = app(PublicProductService::class)->project(app(SourceSnapshot::class)->scalar($product));
            $snapshot = app(PublicProductService::class)->verifiedSnapshot($row->id);
            // Source observations have no ORDER BY. Preserve every fact and compare deterministic field order.
            $lines = explode("\n", $row->projection->research->comparisonAttributes);
            sort($lines, SORT_STRING);
            $row->projection->research->comparisonAttributes = implode("\n", $lines);
            $expectedSnapshot = $row->snapshot;
            usort($expectedSnapshot, fn ($a, $b) => strcmp($a->key, $b->key));
            foreach ((array) $row->projection as $key => $value) {
                $this->assertSame(hash('sha256', app(TruthPolicy::class)->canonical($value)), hash('sha256', app(TruthPolicy::class)->canonical($projection[$key] ?? null)), $row->id.' projection.'.$key);
            }
            $this->assertSame(hash('sha256', app(TruthPolicy::class)->canonical($expectedSnapshot)), hash('sha256', app(TruthPolicy::class)->canonical($snapshot)), $row->id.' snapshot');
            $this->assertSame($before, $projection['affiliateUrl']);
            $this->assertSame($before, $product->fresh()->getRawOriginal('affiliateUrl'));
        }
    }
}
