<?php

namespace Tests\Feature;

use App\Domain\Frontend\ProductDiscovery;
use App\Models\Author;
use App\Models\Category;
use App\Models\Content;
use App\Models\EvidenceSource;
use App\Models\Product;
use App\Models\ProductSpec;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductDiscoveryTest extends TestCase
{
    use DatabaseTransactions;

    public function test_discovery_requires_fresh_facts_published_review_matching_surface_and_literal_search(): void
    {
        $source = EvidenceSource::factory()->create(['verifiedAt' => now(), 'sourceType' => 'MANUFACTURER']);
        $category = Category::where('path', '/dogs/harnesses')->firstOrFail();
        $research = (object) ['verificationStatus' => 'VERIFIED', 'lastVerified' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'), 'sourceUrls' => ['https://manufacturer.example.test/source'], 'imagePresentation' => 'NO_IMAGE_CARD', 'featuredOnDogs' => 'true', 'featuredOnHomepage' => 'true', 'featuredCategory' => $category->path];
        $product = Product::factory()->create(['title' => 'Synthetic discovery 100% literal', 'status' => 'PUBLISHED', 'source' => 'MANUAL', 'isDemo' => false, 'research' => $research]);
        DB::table('ProductCategory')->insert(['productId' => $product->id, 'categoryId' => $category->id, 'primary' => true]);
        foreach (['exact_product_name' => 'Synthetic discovery', 'material' => 'Synthetic documented material'] as $key => $value) {
            ProductSpec::forceCreate(['productId' => $product->id, 'sourceId' => $source->id, 'specKey' => $key, 'specValue' => $value, 'valueType' => 'STRING', 'valueState' => 'KNOWN', 'verifiedAt' => now(), 'confidence' => 0.9]);
        }
        $author = Author::forceCreate(['name' => 'Synthetic discovery author', 'slug' => 'synthetic-discovery-author']);
        $review = Content::factory()->create(['status' => 'PUBLISHED', 'type' => 'REVIEW', 'authorId' => $author->id, 'blocks' => [(object) ['type' => 'paragraph', 'text' => str_repeat('Synthetic documented editorial evidence ', 40)]]]);
        DB::table('ContentProduct')->insert(['productId' => $product->id, 'contentId' => $review->id, 'order' => 0]);
        $service = app(ProductDiscovery::class);
        foreach ([['ids' => [$product->id]], ['q' => '100%'], ['surface' => 'dogs', 'category' => $category->path], ['surface' => 'homepage']] as $options) {
            $rows = $service->find($options);
            $this->assertSame([$product->id], array_column(array_column($rows, 'product'), 'id'));
            $this->assertNull($rows[0]['product']['price']);
        }
        $this->assertSame([], $service->find(['ids' => [$product->id], 'surface' => 'cats']));
        $this->assertSame([], $service->find(['ids' => [$product->id], 'category' => '/dogs/beds']));
        $this->assertSame([], $service->find(['q' => '100_']));
        $source->forceFill(['status' => 'BLOCKED'])->save();
        $this->assertSame([], $service->find(['ids' => [$product->id]]));
        $source->forceFill(['status' => 'ACTIVE'])->save();
        $review->forceFill(['status' => 'DRAFT'])->save();
        $this->assertSame([], $service->find(['ids' => [$product->id]]));
    }

    public function test_all_discovery_surfaces_filters_limits_and_exact_destinations_match_read_only_source(): void
    {
        $path = base_path('.runtime/discovery-source.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private read-only discovery source fixture absent');
        }
        $fixture = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $this->travelTo(CarbonImmutable::parse($fixture['asOf']));
        $before = [];
        foreach (['Product', 'Content', 'AffiliateClick', 'AuditLog', 'AmazonSearchBatch'] as $table) {
            $before[$table] = DB::selectOne('SELECT md5(string_agg(to_jsonb(t)::text, \'\' ORDER BY to_jsonb(t)::text)) AS hash FROM "'.$table.'" t')->hash;
        }
        foreach ($fixture['rows'] as $index => $row) {
            $actual = array_map(fn ($r) => ['id' => $r['product']['id'], 'reviewId' => data_get($r['review'], 'id'), 'settings' => $r['settings'], 'affiliateUrl' => $r['product']['affiliateUrl']], app(ProductDiscovery::class)->find($row['options']));
            $this->assertEquals($row['expected'], $actual, 'Discovery source case '.$index);
        }
        foreach ($before as $table => $hash) {
            $this->assertSame($hash, DB::selectOne('SELECT md5(string_agg(to_jsonb(t)::text, \'\' ORDER BY to_jsonb(t)::text)) AS hash FROM "'.$table.'" t')->hash);
        }
    }
}
