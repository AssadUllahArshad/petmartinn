<?php

namespace Tests\Feature;

use App\Domain\Evidence\EvidenceService;
use App\Domain\Evidence\ManifestPolicy;
use App\Models\AdminUser;
use App\Models\Author;
use App\Models\Category;
use App\Models\Content;
use App\Models\EvidenceSource;
use App\Models\PageManifest;
use App\Models\Product;
use App\Models\ProductSpec;
use App\Models\SourceReference;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ManifestWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    public function test_all_50_source_manifest_indexing_blocker_sets_match(): void
    {
        $path = base_path('.runtime/manifest-blockers-fixture.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private source blockers fixture absent.');
        }$rows = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        foreach ($rows as $row) {
            $actual = app(ManifestPolicy::class)->blockers(PageManifest::findOrFail($row['id']));
            $this->assertEqualsCanonicalizing($row['expected'], $actual, 'Indexing blockers mismatch for '.$row['id']);
        }
    }

    private function candidate(string $suffix = 'draft'): array
    {
        return ['title' => 'Synthetic manifest '.$suffix, 'data' => ['pageType' => 'GUIDE', 'slug' => '/guides/migration-manifest-'.$suffix, 'primaryKeyword' => 'migration manifest '.$suffix, 'intentKey' => 'migration-manifest-'.$suffix, 'qualityGate' => '{}', 'uniqueFacts' => '[]', 'sourceIds' => '', 'lastVerified' => '', 'status' => 'RESEARCHED', 'indexable' => 'false']];
    }

    public function test_candidate_save_preserves_unknown_gate_fields_and_never_publishes_or_indexes_implicitly(): void
    {
        $this->actingAs(AdminUser::factory()->create());
        $payload = $this->candidate();
        $payload['data']['qualityGate'] = '{"unknown":{"empty":{}},"futureArray":[]}';
        $payload['data']['secondaryKeywords'] = "first secondary\nsecond secondary";
        $response = $this->postJson('/api/admin/page-manifest', $payload)->assertOk();
        $page = PageManifest::findOrFail($response->json('id'));
        $this->assertFalse($page->indexable);
        $this->assertSame('RESEARCHED', $page->status);
        $this->assertStringStartsWith('https://petsmartinn.com/', $page->canonicalUrl);
        $this->assertInstanceOf(\stdClass::class, $page->qualityGate->unknown->empty);
        $this->assertSame([], $page->qualityGate->futureArray);
        $form = app(EvidenceService::class)->form('page-manifest', $page);
        $this->assertSame("first secondary\nsecond secondary", $form['data']['secondaryKeywords']);
        $this->postJson('/api/admin/page-manifest/'.$page->id, [...$form, 'expectedUpdatedAt' => $page->getRawOriginal('updatedAt')])->assertOk();
        $this->assertSame(['first secondary', 'second secondary'], $page->fresh()->secondaryKeywords);
        $this->get('/guides/migration-manifest-draft')->assertNotFound();
    }

    public function test_incomplete_index_requests_duplicate_intents_and_volatile_paths_are_rejected(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $payload = $this->candidate('blocked');
        $payload['data']['indexable'] = 'true';
        $this->postJson('/api/admin/page-manifest', $payload)->assertStatus(400);
        $this->assertDatabaseMissing('PageManifest', ['slug' => $payload['data']['slug']]);
        $payload = $this->candidate('unique');
        $this->postJson('/api/admin/page-manifest', $payload)->assertOk();
        $payload['data']['slug'] = '/guides/migration-other-candidate';
        $payload['data']['intentKey'] = 'migration-other-candidate';
        $this->postJson('/api/admin/page-manifest', $payload)->assertStatus(400);
        $payload = $this->candidate('year');
        $payload['data']['slug'] = '/guides/migration-2026-selection';
        $this->postJson('/api/admin/page-manifest', $payload)->assertStatus(400);
    }

    public function test_indexing_requires_every_gate_a_named_current_audit_and_real_published_evidence(): void
    {
        $owner = AdminUser::factory()->owner()->create();
        $this->actingAs($owner);
        $a = EvidenceSource::factory()->create(['verifiedAt' => now(), 'status' => 'ACTIVE']);
        $b = EvidenceSource::factory()->create(['verifiedAt' => now(), 'status' => 'ACTIVE']);
        $author = new Author;
        $author->forceFill(['name' => 'Synthetic fixture author', 'slug' => 'migration-manifest-fixture-author'])->save();
        $product = Product::factory()->create(['status' => 'PUBLISHED', 'pros' => ['Documented fixture feature'], 'cons' => ['Documented fixture limitation']]);
        foreach ([['fixture_color', 'blue', 'STRING'], ['fixture_closure', false, 'BOOLEAN']] as [$key,$value,$type]) {
            $spec = new ProductSpec;
            $spec->forceFill(['productId' => $product->id, 'sourceId' => $a->id, 'specKey' => $key, 'specValue' => $value, 'valueType' => $type, 'verifiedAt' => now(), 'confidence' => 0.9, 'decisionCritical' => true, 'valueState' => $value === false ? 'VERIFIED_FALSE' : 'KNOWN'])->save();
        }
        $article = Content::factory()->create(['type' => 'REVIEW', 'slug' => 'migration-qualified-review', 'status' => 'PUBLISHED', 'authorId' => $author->id, 'blocks' => [(object) ['type' => 'paragraph', 'text' => implode(' ', array_fill(0, 130, 'Documented'))]], 'specialized' => (object) ['quickVerdict' => 'A bounded synthetic fixture verdict']]);
        DB::table('ContentProduct')->insert(['contentId' => $article->id, 'productId' => $product->id, 'order' => 0]);
        $category = Category::where('path', '/dogs/harnesses')->firstOrFail();
        DB::table('ContentCategory')->insert(['contentId' => $article->id, 'categoryId' => $category->id]);
        foreach ([$a, $b] as $source) {
            $citation = new SourceReference;
            $citation->forceFill(['contentId' => $article->id, 'title' => $source->title, 'url' => $source->url])->save();
        }
        $gates = array_fill_keys(ManifestPolicy::ELIGIBILITY, true);
        $gates['parentPath'] = $category->path;
        $payload = ['title' => 'Qualified synthetic review', 'data' => ['pageType' => 'PRODUCT_REVIEW', 'slug' => '/reviews/migration-qualified-review', 'primaryKeyword' => 'migration qualified review', 'intentKey' => 'migration-qualified-review', 'qualityGate' => json_encode((object) $gates), 'uniqueFacts' => '["Documented fixture color","Documented fixture closure"]', 'sourceIds' => $a->id."\n".$b->id, 'lastVerified' => now()->toDateString(), 'status' => 'READY TO PUBLISH', 'indexable' => 'false', 'entityId' => $product->id, 'contentId' => $article->id, 'intent' => 'A distinct synthetic buyer task', 'summary' => 'Two documented fixture attributes establish the bounded decision.']];
        $response = $this->postJson('/api/admin/page-manifest', $payload)->assertOk();
        $page = PageManifest::findOrFail($response->json('id'));
        $auditGates = array_fill_keys(ManifestPolicy::AUDIT, true);
        $evidence = array_fill_keys(ManifestPolicy::AUDIT, [$a->id, $b->id]);
        $this->postJson('/api/admin/content-audits', ['title' => 'Named fixture quality audit', 'data' => ['pageId' => $page->id, 'gates' => json_encode((object) $auditGates), 'evidence' => json_encode((object) $evidence)]])->assertOk();
        $this->assertSame([], app(ManifestPolicy::class)->blockers($page));
        $payload['data']['indexable'] = 'true';
        $this->postJson('/api/admin/page-manifest/'.$page->id, [...$payload, 'expectedUpdatedAt' => $page->getRawOriginal('updatedAt')])->assertOk();
        $this->assertTrue($page->fresh()->indexable);
        $article->forceFill(['title' => 'Changed after the fixture audit'])->save();
        $this->assertContains('Page/article changed after audit; add a fresh audit', app(ManifestPolicy::class)->blockers($page->fresh()));
    }
}
