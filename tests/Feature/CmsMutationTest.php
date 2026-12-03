<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Content;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class CmsMutationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_editor_can_create_update_and_delete_draft_content_with_an_audit_and_revision(): void
    {
        $admin = AdminUser::factory()->create();
        $this->actingAs($admin);
        $response = $this->postJson('/api/admin/blog', ['title' => 'CMS regression article', 'slug' => 'cms-regression-article', 'blocks' => [['type' => 'paragraph', 'text' => ' Keep exact spacing. ']]])->assertOk();
        $article = Content::findOrFail($response->json('id'));
        $this->assertSame(' Keep exact spacing. ', $article->blocks[0]->text);
        $this->postJson('/api/admin/blog/'.$article->id, ['title' => 'Changed article', 'expectedUpdatedAt' => $article->getRawOriginal('updatedAt')])->assertOk();
        $this->assertDatabaseHas('EditorialRecord', ['kind' => 'article-revisions', 'title' => 'CMS regression article']);
        $this->assertDatabaseHas('AuditLog', ['adminId' => $admin->id, 'entityId' => $article->id, 'action' => 'updated']);
        $this->deleteJson('/api/admin/blog/'.$article->id)->assertOk();
        $this->assertDatabaseMissing('Content', ['id' => $article->id]);
    }

    public function test_product_editor_cannot_replace_an_existing_affiliate_url_or_forge_verification(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $product = Product::factory()->create(['affiliateUrl' => 'https://www.amazon.com/dp/B000000001?tag=original-20', 'research' => (object) ['affiliateControl' => (object) ['disabled' => true]]]);
        $this->postJson('/api/admin/products/'.$product->id, ['affiliateUrl' => 'https://www.amazon.com/dp/B000000002?tag=changed-20', 'expectedUpdatedAt' => $product->getRawOriginal('updatedAt')])->assertStatus(400);
        $this->postJson('/api/admin/products/'.$product->id, ['research' => (object) ['affiliateControl' => (object) ['disabled' => false]], 'expectedUpdatedAt' => $product->getRawOriginal('updatedAt')])->assertStatus(400);
        $this->assertSame('https://www.amazon.com/dp/B000000001?tag=original-20', $product->fresh()->affiliateUrl);
        $this->assertTrue($product->fresh()->research->affiliateControl->disabled);
    }

    public function test_stale_edits_and_cross_resource_ids_are_rejected(): void
    {
        $this->actingAs(AdminUser::factory()->create());
        $article = Content::factory()->create();
        $this->postJson('/api/admin/blog/'.$article->id, ['title' => 'Lost update', 'expectedUpdatedAt' => '2000-01-01 00:00:00'])->assertConflict();
        $this->postJson('/api/admin/reviews/'.$article->id, ['title' => 'Wrong resource', 'expectedUpdatedAt' => $article->getRawOriginal('updatedAt')])->assertNotFound();
        $this->assertSame('Migration test article', $article->fresh()->title);
    }

    public function test_publication_cannot_skip_medical_or_product_verification(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $this->postJson('/api/admin/pet-health', ['title' => 'Unreviewed health article', 'slug' => 'unreviewed-health', 'type' => 'HEALTH', 'status' => 'PUBLISHED'])->assertStatus(400);
        $this->postJson('/api/admin/products', ['title' => 'Unverified product', 'slug' => 'unverified-product', 'status' => 'PUBLISHED', 'affiliateUrl' => 'https://example.invalid/shop'])->assertStatus(400);
        $this->assertDatabaseMissing('Content', ['slug' => 'unreviewed-health']);
        $this->assertDatabaseMissing('Product', ['slug' => 'unverified-product']);
    }

    public function test_two_edits_in_the_same_millisecond_cannot_reuse_a_stale_version(): void
    {
        $this->freezeSecond();
        $this->actingAs(AdminUser::factory()->create());
        $article = Content::factory()->create();
        $version = $article->getRawOriginal('updatedAt');
        $this->postJson('/api/admin/blog/'.$article->id, ['title' => 'First frozen-clock edit', 'expectedUpdatedAt' => $version])->assertOk();
        $this->postJson('/api/admin/blog/'.$article->id, ['title' => 'Stale frozen-clock edit', 'expectedUpdatedAt' => $version])->assertConflict();
        $this->assertSame('First frozen-clock edit', $article->fresh()->title);
    }
}
