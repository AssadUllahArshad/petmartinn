<?php

namespace Tests\Feature;

use App\Domain\Amazon\CatalogService;
use App\Domain\Database\MySqlNamedLock;
use App\Livewire\Admin\AmazonWorkspace;
use App\Models\AdminUser;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class AmazonWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['amazon.mock' => true, 'amazon.marketplace' => 'www.amazon.com']);
    }

    private function category(): Category
    {
        return Category::where('path', '/dogs/harnesses')->firstOrFail();
    }

    public function test_mock_preview_import_duplicate_exclusion_and_sync_are_persisted_without_publication(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $service = app(CatalogService::class);
        $preview = $service->search(['categoryId' => $this->category()->id]);
        $this->assertTrue($preview['mock']);
        $this->assertNotEmpty($preview['results']);
        $item = $preview['results'][0];
        $selection = ['batchId' => $preview['batchId'], 'asins' => [$item['asin']]];
        $result = $service->import($selection);
        $product = Product::findOrFail($result['imported'][0]['id']);
        $this->assertSame('DRAFT', $product->status);
        $this->assertSame('AMAZON_MOCK', $product->source);
        $this->assertTrue($product->isDemo);
        $this->assertSame($item['affiliateUrl'], $product->affiliateUrl);
        $product->forceFill(['editorialSummary' => 'Keep authored copy', 'seo' => (object) ['title' => 'Keep SEO'], 'research' => (object) ['affiliateControl' => (object) ['disabled' => true]]])->save();
        $duplicate = $service->import($selection);
        $this->assertSame([$item['asin']], $duplicate['duplicates']);
        $this->assertSame(1, $service->sync([$product->id])['synced']);
        $fresh = $product->fresh();
        $this->assertSame('Keep authored copy', $fresh->editorialSummary);
        $this->assertSame('Keep SEO', $fresh->seo->title);
        $this->assertSame($item['affiliateUrl'], $fresh->affiliateUrl);
        $this->assertTrue($fresh->research->affiliateControl->disabled);
        $this->assertDatabaseHas('AuditLog', ['action' => 'amazon_imported', 'entityId' => $product->id]);
        $service->exclude($selection);
        $next = $service->search(['categoryId' => $this->category()->id]);
        $this->assertNotContains($item['asin'], array_column($next['results'], 'asin'));
        Http::assertNothingSent();
    }

    public function test_another_admin_cannot_import_a_preview_or_forge_a_selected_asin(): void
    {
        $service = app(CatalogService::class);
        $this->actingAs(AdminUser::factory()->create());
        $preview = $service->search(['categoryId' => $this->category()->id]);
        $this->actingAs(AdminUser::factory()->create());
        $this->expectException(ValidationException::class);
        $service->import(['batchId' => $preview['batchId'], 'asins' => [$preview['results'][0]['asin']]]);
    }

    public function test_changed_mock_mode_invalidates_preview(): void
    {
        $this->actingAs(AdminUser::factory()->create());
        $service = app(CatalogService::class);
        $preview = $service->search(['categoryId' => $this->category()->id]);
        config(['amazon.mock' => false]);
        $this->expectException(ValidationException::class);
        $service->import(['batchId' => $preview['batchId'], 'asins' => [$preview['results'][0]['asin']]]);
    }

    public function test_editor_cannot_change_rules_and_endpoint_rejects_foreign_origin(): void
    {
        $this->actingAs(AdminUser::factory()->create());
        $this->withHeader('Origin', 'https://evil.invalid')->postJson('/api/admin/amazon/search', ['categoryId' => $this->category()->id])->assertForbidden();
        $this->withHeader('Origin', config('app.url'))->postJson('/api/admin/amazon/rules', [])->assertForbidden();
    }

    public function test_owner_workspace_routes_render_without_exposing_server_credentials(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        config(['amazon.credential_secret' => 'hidden-fixture-secret']);
        foreach (['/admin/amazon/product-finder', '/admin/amazon/imported', '/admin/amazon/import-rules', '/admin/amazon/logs', '/admin/settings/amazon'] as $path) {
            $this->get($path)->assertOk()->assertDontSee('hidden-fixture-secret');
        }
        Livewire::test(AmazonWorkspace::class)->set('categoryId', $this->category()->id)->call('search')->assertHasNoErrors()->assertSee('Mock');
    }

    public function test_blank_numeric_filters_do_not_become_zero_and_inverted_ranges_are_rejected(): void
    {
        $service = app(CatalogService::class);
        $query = $service->finder(['categoryId' => $this->category()->id, 'minPrice' => '', 'maxPrice' => null]);
        $this->assertArrayNotHasKey('minPrice', $query);
        $this->assertArrayNotHasKey('maxPrice', $query);
        $this->expectException(ValidationException::class);
        $service->finder(['categoryId' => $this->category()->id, 'minPrice' => '100', 'maxPrice' => '20']);
    }

    public function test_database_import_lock_is_released_and_duplicate_rows_are_preserved(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $service = app(CatalogService::class);
        $first = $service->search(['categoryId' => $this->category()->id]);
        $second = $service->search(['categoryId' => $this->category()->id]);
        $asin = $first['results'][0]['asin'];
        $created = $service->import(['batchId' => $first['batchId'], 'asins' => [$asin]]);
        $product = Product::findOrFail($created['imported'][0]['id']);
        $original = $product->getRawOriginal();
        $connection = DB::getDefaultConnection();
        config(['database.connections.amazon_lock_probe' => config('database.connections.'.$connection)]);
        $probe = DB::connection('amazon_lock_probe');
        $lockName = app(MySqlNamedLock::class)->lockName('amazon:import');
        try {
            $probe->beginTransaction();
            $lock = $probe->selectOne('SELECT GET_LOCK(?, 10) AS acquired', [$lockName]);
            $this->assertSame('1', (string) $lock->acquired);
            $released = $probe->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
            $this->assertSame('1', (string) $released->released);
            $duplicate = $service->import(['batchId' => $second['batchId'], 'asins' => [$asin]]);
            $this->assertSame([$asin], $duplicate['duplicates']);
            $this->assertSame([], $duplicate['imported']);
            $this->assertSame($original, $product->fresh()->getRawOriginal());
            $this->assertSame(1, Product::where('amazonAsin', $asin)->count());
        } finally {
            $probe->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
            $probe->rollBack();
            DB::purge('amazon_lock_probe');
        }
        Http::assertNothingSent();
    }
}
