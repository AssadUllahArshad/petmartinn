<?php

namespace Tests\Feature;

use App\Domain\Affiliate\AffiliateCsv;
use App\Livewire\Admin\AffiliateWorkspace;
use App\Models\AdminUser;
use App\Models\Content;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class AffiliateBulkTest extends TestCase
{
    use DatabaseTransactions;

    public function test_csv_round_trip_keeps_encoded_bytes_commas_and_newlines(): void
    {
        $csv = app(AffiliateCsv::class);
        $url = 'https://example.invalid/p?x=a,b&tag=one%2Ftwo&tag=second';
        $rows = [['id' => 'exact-id', 'affiliateUrl' => $url, 'merchant' => 'Other', 'amazonAsin' => '', 'buttonText' => "View \"merchant\"\nnext", 'disabled' => true, 'updatedAt' => '2026-11-28T00:00:00.000Z']];
        $decoded = $csv->parse($csv->export($rows));
        $this->assertSame($url, $decoded[0]['affiliateUrl']);
        $this->assertSame($rows[0]['buttonText'], $decoded[0]['buttonText']);
        $this->expectException(\InvalidArgumentException::class);
        $csv->parse('productId,affiliateUrl'."\n".'exact-id,"unclosed');
    }

    public function test_stale_second_row_rolls_back_the_whole_import_and_audits(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $a = Product::factory()->create(['merchant' => 'Other', 'affiliateUrl' => 'https://example.invalid/a']);
        $b = Product::factory()->create(['merchant' => 'Other', 'affiliateUrl' => 'https://example.invalid/b']);
        $article = Content::factory()->create(['blocks' => [(object) ['type' => 'product', 'productId' => $a->id, 'affiliateUrl' => $a->affiliateUrl]]]);
        $rows = [];
        foreach ([$a, $b] as $p) {
            $rows[] = ['productId' => $p->id, 'entry' => ['merchant' => 'Other', 'affiliateUrl' => $p->affiliateUrl.'-new', 'amazonAsin' => '', 'buttonText' => 'View merchant', 'disabled' => true, 'matchConfirmed' => false, 'expectedUpdatedAt' => $p === $b ? '2000-01-01T00:00:00Z' : $p->getRawOriginal('updatedAt'), 'replacementApproved' => true, 'trackingChangeApproved' => false]];
        }
        $this->postJson('/api/admin/affiliate-links/bulk', ['rows' => $rows])->assertConflict();
        $this->assertSame($a->affiliateUrl, $a->fresh()->affiliateUrl);
        $this->assertSame($a->affiliateUrl, $article->fresh()->blocks[0]->affiliateUrl);
        $this->assertDatabaseMissing('EditorialRecord', ['kind' => 'article-revisions', 'title' => $article->title]);
        $this->assertSame($b->affiliateUrl, $b->fresh()->affiliateUrl);
        $this->assertDatabaseMissing('AuditLog', ['entityId' => $a->id]);
    }

    public function test_livewire_workspace_loads_and_editor_is_denied_import(): void
    {
        $this->actingAs(AdminUser::factory()->create());
        $this->get('/admin/affiliate-links')->assertOk()->assertSee('Affiliate verification');
        Livewire::test(AffiliateWorkspace::class)->set('csv', "productId,affiliateUrl\ninvalid,https://example.invalid")->call('inspectImport')->assertForbidden();
    }
}
