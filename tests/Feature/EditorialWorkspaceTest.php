<?php

namespace Tests\Feature;

use App\Livewire\Admin\AffiliateWorkspace;
use App\Livewire\Admin\RecordEditor;
use App\Models\AdminUser;
use App\Models\Content;
use App\Models\EditorialRecord;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class EditorialWorkspaceTest extends TestCase
{
    use DatabaseTransactions;

    public function test_preserved_research_and_editorial_views_are_private_and_do_not_publish(): void
    {
        $this->actingAs(AdminUser::factory()->create());
        $before = [Product::count(), Content::where('status', 'PUBLISHED')->count(), EditorialRecord::count()];

        foreach (['articles', 'dogs', 'cats', 'schema', 'sitemap', 'indexing-controls', 'medical-reviews', 'source-verification', 'research-queue', 'keyword-research', 'competitors', 'sources', 'editorial-workflow', 'internal-links', 'content-updates'] as $workspace) {
            $this->get('/admin/'.$workspace)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        }
        $this->get('/admin/research-queue')->assertSee('34 scheduled existing briefs')->assertSee('not public Product records');
        $this->get('/admin/internal-links')->assertSee('449 preserved proposals')->assertSee('Nothing is auto-approved');

        $this->assertSame($before, [Product::count(), Content::where('status', 'PUBLISHED')->count(), EditorialRecord::count()]);
    }

    public function test_product_shortcut_opens_exact_affiliate_record_and_media_tab(): void
    {
        $p = Product::factory()->create();
        $this->actingAs(AdminUser::factory()->owner()->create());

        Livewire::withQueryParams(['product' => $p->id])->test(AffiliateWorkspace::class)->assertSet('productId', $p->id)->assertSet('affiliateUrl', '');
        Livewire::withQueryParams(['tab' => 'Media'])->test(RecordEditor::class, ['resource' => 'products', 'id' => $p->id])->assertSet('tab', 'Media')->assertSee('Product editorial workflow')->assertSee('Add Affiliate Link');
        $this->get('/admin/redirects')->assertOk()->assertSee('Built-in 301 retirement rules');
    }

    public function test_editors_cannot_access_owner_redirects_and_visitors_cannot_read_research(): void
    {
        $this->get('/admin/research-queue')->assertRedirect('/admin/login');
        $this->actingAs(AdminUser::factory()->create())->get('/admin/redirects')->assertForbidden();
    }
}
