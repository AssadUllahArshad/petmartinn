<?php

namespace Tests\Feature;

use App\Domain\Affiliate\ClickAnalytics;
use App\Models\AdminUser;
use App\Models\AffiliateClick;
use App\Models\Content;
use App\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class ClickAnalyticsTest extends TestCase
{
    use DatabaseTransactions;

    private function click(array $attributes = []): AffiliateClick
    {
        $click = new AffiliateClick;
        $click->forceFill(array_replace(['productTitle' => 'Old title', 'merchant' => 'Amazon', 'categoryNames' => ['Harnesses'], 'createdAt' => '2040-04-15 12:00:00'], $attributes))->save();

        return $click;
    }

    public function test_identity_grouping_legacy_clicks_and_inclusive_end_date(): void
    {
        $p = Product::factory()->create(['title' => 'Current product']);
        $c = Content::factory()->create(['title' => 'Current article', 'type' => 'REVIEW']);
        $this->click(['productId' => $p->id, 'contentId' => $c->id, 'contentTitle' => 'Old article', 'ctaPlacement' => 'hero']);
        $this->click(['productId' => $p->id, 'contentId' => $c->id, 'productTitle' => 'Renamed', 'contentTitle' => 'Renamed article', 'ctaPlacement' => 'hero', 'createdAt' => '2040-04-15 23:59:59.999']);
        $this->click(['sourcePage' => '/historic-source']);
        $this->click(['createdAt' => '2040-04-16 00:00:00']);
        $this->click(['createdAt' => '2040-04-14 23:59:59.999']);

        $r = app(ClickAnalytics::class)->report(['from' => '2040-04-15', 'to' => '2040-04-15']);

        $this->assertSame(3, $r['count']);
        $this->assertSame(2, (int) $r['products']->sole()->total);
        $this->assertSame('Current product', $r['products']->sole()->productTitle);
        $this->assertSame('Current article', $r['articles']->sole()->contentTitle);
        $this->assertSame(2, (int) $r['placements']->sole()->total);
        $this->assertSame(3, $r['categories']['Harnesses']);
        $this->assertSame(2, app(ClickAnalytics::class)->report(['from' => '2040-04-15', 'to' => '2040-04-15', 'contentType' => 'REVIEW'])['count']);
    }

    public function test_private_read_only_report_escapes_historical_labels(): void
    {
        $this->click(['productTitle' => '<script>unsafe()</script>', 'sourcePage' => '/historic-source']);
        $before = AffiliateClick::count();
        $this->actingAs(AdminUser::factory()->create());

        $this->get('/admin/affiliate-clicks?from=2040-04-15&to=2040-04-15')->assertOk()->assertSee('not Amazon sales, conversions or earnings')->assertSee('/historic-source')->assertSee('&lt;script&gt;unsafe()&lt;/script&gt;', false)->assertDontSee('<script>unsafe()</script>', false)->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $this->assertSame($before, AffiliateClick::count());
    }

    public function test_invalid_dates_and_array_filters_use_safe_defaults(): void
    {
        $this->travelTo(CarbonImmutable::parse('2040-04-30T12:00:00Z'));
        $this->click();

        $r = app(ClickAnalytics::class)->report(['from' => '2040-02-31', 'to' => ['invalid'], 'contentType' => ['REVIEW']]);

        $this->assertSame('2040-03-31T12:00:00+00:00', $r['start']->toIso8601String());
        $this->assertSame(1, $r['count']);
        $this->assertNull($r['type']);
    }

    public function test_report_requires_active_editor(): void
    {
        $this->get('/admin/affiliate-clicks')->assertRedirect('/admin/login');
        $this->actingAs(AdminUser::factory()->inactive()->create())->get('/admin/affiliate-clicks')->assertRedirect('/admin/login');
    }
}
