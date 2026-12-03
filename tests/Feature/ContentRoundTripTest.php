<?php

namespace Tests\Feature;

use App\Domain\Admin\RecordService;
use App\Domain\Admin\RecordSnapshot;
use App\Domain\Admin\ResourceRegistry;
use App\Livewire\Admin\RecordEditor;
use App\Models\AdminUser;
use App\Models\Content;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class ContentRoundTripTest extends TestCase
{
    use DatabaseTransactions;

    public function test_existing_unknown_blocks_workflow_metadata_faq_ids_and_source_ids_survive_a_round_trip(): void
    {
        $this->actingAs(AdminUser::factory()->create());
        $blocks = [(object) ['type' => 'paragraph', 'text' => 'Preserve <script>as text</script>', 'futureField' => (object) ['untouched' => true]], (object) ['type' => 'future-block', 'payload' => (object) ['unknown' => null, 'false' => false, 'zero' => 0]]];
        $article = Content::factory()->create(['blocks' => $blocks, 'production' => (object) ['fullContent' => (object) ['sourceState' => 'PENDING', 'future' => new \stdClass]]]);
        DB::table('FAQItem')->insert(['id' => 'cms-keep-faq-id', 'contentId' => $article->id, 'question' => 'A question?', 'answer' => 'An answer', 'order' => 0]);
        DB::table('SourceReference')->insert(['id' => 'cms-keep-source-id', 'contentId' => $article->id, 'title' => 'Real source', 'url' => 'https://example.invalid/source', 'accessedAt' => '2026-01-01 00:00:00']);
        $storedBlocks = DB::table('Content')->where('id', $article->id)->value('blocks');
        $snapshot = app(RecordSnapshot::class)->capture('blog', $article->fresh());
        $patch = array_intersect_key($snapshot, array_flip(array_keys(app(ResourceRegistry::class)->schema('blog'))));
        $patch['expectedUpdatedAt'] = $snapshot['expectedUpdatedAt'];
        app(RecordService::class)->save('blog', $article->id, $patch);
        $this->assertSame($storedBlocks, DB::table('Content')->where('id', $article->id)->value('blocks'));
        $this->assertDatabaseHas('FAQItem', ['id' => 'cms-keep-faq-id', 'contentId' => $article->id]);
        $this->assertDatabaseHas('SourceReference', ['id' => 'cms-keep-source-id', 'contentId' => $article->id, 'accessedAt' => '2026-01-01 00:00:00']);
        $this->assertSame('PENDING', $article->fresh()->production->fullContent->sourceState);
    }

    public function test_cross_article_child_ids_cannot_be_reassigned(): void
    {
        $this->actingAs(AdminUser::factory()->create());
        $a = Content::factory()->create();
        $b = Content::factory()->create();
        DB::table('FAQItem')->insert(['id' => 'cms-foreign-faq', 'contentId' => $a->id, 'question' => 'Question', 'answer' => 'Answer']);
        $this->postJson('/api/admin/blog/'.$b->id, ['expectedUpdatedAt' => $b->getRawOriginal('updatedAt'), 'faqs' => [['id' => 'cms-foreign-faq', 'question' => 'Hijacked', 'answer' => 'Changed']]])->assertStatus(400);
        $this->assertDatabaseHas('FAQItem', ['id' => 'cms-foreign-faq', 'contentId' => $a->id, 'question' => 'Question']);
    }

    public function test_livewire_and_api_round_trips_keep_nested_empty_objects_distinct_from_arrays(): void
    {
        $this->withoutVite();
        $this->actingAs(AdminUser::factory()->create());
        $article = Content::factory()->create(['blocks' => [(object) ['type' => 'future-block', 'payload' => (object) ['object' => new \stdClass, 'array' => []]]]]);
        $stored = DB::table('Content')->where('id', $article->id)->value('blocks');
        Livewire::test(RecordEditor::class, ['resource' => 'blog', 'id' => $article->id])->call('save')->assertHasNoErrors();
        $this->assertSame($stored, DB::table('Content')->where('id', $article->id)->value('blocks'));
        $article->refresh();
        $this->postJson('/api/admin/blog/'.$article->id, ['expectedUpdatedAt' => $article->getRawOriginal('updatedAt'), 'blocks' => $article->blocks])->assertOk();
        $this->assertSame($stored, DB::table('Content')->where('id', $article->id)->value('blocks'));
    }
}
