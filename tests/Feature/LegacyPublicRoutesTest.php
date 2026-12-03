<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\Content;
use App\Models\PageManifest;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class LegacyPublicRoutesTest extends TestCase
{
    use DatabaseTransactions;

    public function test_preserved_product_reference_has_no_canonical_or_invented_schema(): void
    {
        $this->get('/product/benebone-wishbone')->assertOk()->assertSee('Product research reference | Petsmartinn')->assertSee('noindex, follow')->assertDontSee('rel="canonical"', false)->assertDontSee('application/ld+json', false)->assertDontSee('LOCAL DEVELOPMENT');
    }

    public function test_demo_products_redirect_and_drafts_remain_private(): void
    {
        $demo = Product::factory()->create(['status' => 'PUBLISHED', 'isDemo' => true]);
        $draft = Product::factory()->create();

        $this->get('/product/'.$demo->slug)->assertStatus(301)->assertRedirect('/best');
        $this->get('/product/'.$draft->slug)->assertNotFound()->assertHeader('X-Robots-Tag', 'noindex, follow');
    }

    public function test_author_profile_displays_only_published_work_and_escapes_bio(): void
    {
        $author = new Author;
        $author->forceFill(['name' => 'Migration writer', 'slug' => 'migration-test-writer', 'bio' => '<script>unsafe()</script>'])->save();
        Content::factory()->create(['authorId' => $author->id, 'title' => 'Public writer article', 'status' => 'PUBLISHED']);
        Content::factory()->create(['authorId' => $author->id, 'title' => 'Private writer article']);

        $this->get('/authors/'.$author->slug)->assertOk()->assertSee('Migration writer')->assertSee('Public writer article')->assertDontSee('Private writer article')->assertSee('&lt;script&gt;unsafe()&lt;/script&gt;', false)->assertDontSee('rel="canonical"', false);
        $this->get('/authors/no-such-author')->assertNotFound()->assertHeader('X-Robots-Tag', 'noindex, follow');
    }

    public function test_manifest_alias_redirect_preserves_canonical_precedence_and_draft_privacy(): void
    {
        $article = Content::factory()->create(['status' => 'PUBLISHED', 'type' => 'REVIEW', 'slug' => 'migration-old-review']);
        $manifest = new PageManifest;
        $manifest->forceFill(['contentId' => $article->id, 'pageType' => 'REVIEW', 'slug' => '/reviews/migration-new-review', 'canonicalUrl' => 'https://petsmartinn.com/reviews/migration-new-review', 'intentKey' => 'migration-alias-fixture', 'primaryKeyword' => 'migration alias fixture', 'intent' => 'review', 'title' => 'Migrated review', 'h1' => 'Migrated review'])->save();

        $this->get('/reviews/migration-old-review')->assertStatus(301)->assertRedirect('/reviews/migration-new-review');
        $this->get('/reviews/migration-new-review')->assertOk();
        $article->forceFill(['status' => 'DRAFT'])->save();
        $this->get('/reviews/migration-old-review')->assertNotFound();
        $this->get('/reviews/migration-new-review')->assertNotFound();
    }
}
