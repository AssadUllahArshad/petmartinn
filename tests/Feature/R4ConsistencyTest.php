<?php

namespace Tests\Feature;

use App\Domain\Affiliate\OwnerAlignment;
use App\Models\AdminUser;
use App\Models\AffiliateClick;
use App\Models\Content;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class R4ConsistencyTest extends TestCase
{
    use DatabaseTransactions;

    private const COMPARISONS = [
        'full-compare-catit-cat-carrier-catit-cabrio-carrier',
        'phase3a-content-air-sherpa',
        'full-compare-catit-pixi-litter-box-catit-airsift-litter-box',
        'full-compare-catit-vesper-base-catit-vesper-box',
    ];

    private function aligned(): AdminUser
    {
        $this->assertSame('petsmartinn_laravel_test', DB::selectOne('select current_database() as name')->name);
        $this->actingAs($owner = AdminUser::factory()->owner()->create());
        app(OwnerAlignment::class)->apply($owner);

        return $owner;
    }

    private function assertCurrentComparison(Content $article): void
    {
        $plan = app(OwnerAlignment::class)->plan();
        $table = collect($article->blocks)->firstWhere('type', 'table');
        $this->assertNotNull($table, $article->id.' needs its comparison table');
        foreach (data_get($table, 'rows') as $row) {
            foreach ($row as $cell) {
                $this->assertIsString($cell);
            }
        }
        foreach ($article->products()->with('product')->get() as $relation) {
            $product = $relation->product;
            $this->assertStringContainsString($product->title, $article->title);
            $rows = collect(data_get($table, 'rows'));
            $row = $rows->first(fn ($row) => data_get($row, '0') === $product->title);
            $this->assertNotNull($row, $article->id.' missing '.$product->title);
            if (isset($plan['corrections'][$product->id])) {
                $this->assertSame($plan['corrections'][$product->id]['variant'], data_get($row, '1'));
            }
        }
        $path = data_get($article->production, 'fullContent.canonicalPath');
        $this->assertNotEmpty($path);
        $this->get($path)->assertOk()->assertSee($article->title);
    }

    public function test_a_changed_second_product_refreshes_comparison_title_table_and_variant(): void
    {
        $this->aligned();
        foreach (self::COMPARISONS as $id) {
            $this->assertCurrentComparison(Content::findOrFail($id));
        }
    }

    public function test_scoped_repair_is_idempotent_and_preserves_products_urls_authorizations_clicks_and_other_articles(): void
    {
        $owner = $this->aligned();
        foreach (self::COMPARISONS as $id) {
            Content::findOrFail($id)->forceFill(['title' => 'Prior comparison scope', 'blocks' => [['type' => 'paragraph', 'text' => 'Prior variant.']]])->save();
        }
        $products = Product::orderBy('id')->get()->map->getRawOriginal()->all();
        $clicks = AffiliateClick::orderBy('id')->get()->map->getRawOriginal()->all();
        $otherArticles = Content::whereNotIn('id', self::COMPARISONS)->orderBy('id')->get()->map->getRawOriginal()->all();
        $result = app(OwnerAlignment::class)->repairConsistency($owner);
        $this->assertEqualsCanonicalizing(self::COMPARISONS, $result['comparisonsRepaired']);
        foreach (self::COMPARISONS as $id) {
            $this->assertCurrentComparison(Content::findOrFail($id));
        }
        $this->assertSame($products, Product::orderBy('id')->get()->map->getRawOriginal()->all());
        $this->assertSame($clicks, AffiliateClick::orderBy('id')->get()->map->getRawOriginal()->all());
        $this->assertSame($otherArticles, Content::whereNotIn('id', self::COMPARISONS)->orderBy('id')->get()->map->getRawOriginal()->all());
        $this->assertSame([], app(OwnerAlignment::class)->repairConsistency($owner)['comparisonsRepaired']);
    }
}
