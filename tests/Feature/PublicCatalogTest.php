<?php

namespace Tests\Feature;

use App\Domain\Frontend\PublishedCatalog;
use App\Models\Content;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class PublicCatalogTest extends TestCase
{
    use DatabaseTransactions;

    public function test_projection_preserves_all_source_paths_and_published_identities(): void
    {
        $fixture = base_path('.runtime/public-baseline.json');
        if (! is_file($fixture)) {
            $this->markTestSkipped('Private baseline absent.');
        }
        $baseline = json_decode(file_get_contents($fixture), true, 512, JSON_THROW_ON_ERROR);
        $frame = app(PublishedCatalog::class)->load();
        $this->assertEqualsCanonicalizing(array_column($baseline['paths'], 'path'), $frame['paths']);
        foreach ($baseline['paths'] as $entry) {
            $this->assertSame($entry['indexEligible'], app(PublishedCatalog::class)->indexable($frame, $entry['path']), $entry['path']);
        }
        foreach (['publishedContentIds' => 'pages', 'publishedProductIds' => 'products', 'brandIds' => 'brands'] as $key => $collection) {
            $this->assertEqualsCanonicalizing($baseline[$key], $frame[$collection]->pluck('id')->all(), $key);
        }
        $this->assertFalse(app(PublishedCatalog::class)->indexable($frame, '/search'));
        $this->assertFalse(app(PublishedCatalog::class)->indexable($frame, '/compare'));
    }

    public function test_a_draft_cannot_enter_public_projection_by_setting_full_content_metadata(): void
    {
        $draft = Content::factory()->create(['production' => (object) ['fullContent' => (object) ['canonicalPath' => '/never-public-draft', 'scope' => 'ARTICLE']]]);
        $frame = app(PublishedCatalog::class)->load();
        $this->assertNotContains('/never-public-draft', $frame['paths']);
        $this->assertFalse($frame['pages']->contains('id', $draft->id));
    }
}
