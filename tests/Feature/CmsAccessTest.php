<?php

namespace Tests\Feature;

use App\Livewire\Admin\RecordEditor;
use App\Models\AdminUser;
use App\Models\Content;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class CmsAccessTest extends TestCase
{
    use DatabaseTransactions;

    public function test_owner_only_resources_reject_editors_and_guest_writes_return_401(): void
    {
        $this->postJson('/api/admin/brands', ['name' => 'Not allowed', 'slug' => 'not-allowed'])->assertUnauthorized();
        $this->actingAs(AdminUser::factory()->create());
        foreach (['users', 'settings', 'homepage', 'redirects'] as $resource) {
            $this->get('/admin/'.$resource)->assertForbidden();
        }
        $this->postJson('/api/admin/users', ['name' => 'Injected owner', 'email' => 'injected@example.invalid', 'role' => 'OWNER', 'password' => 'not-a-real-password', 'active' => true])->assertForbidden();
    }

    public function test_dashboard_and_content_editor_render_real_imported_data(): void
    {
        $this->withoutVite();
        $this->actingAs(AdminUser::factory()->create());
        $this->get('/admin')->assertOk()->assertSee('Publication overview');
        $this->get('/admin/blog')->assertOk()->assertSee('Blog');
        $article = Content::factory()->create();
        Livewire::test(RecordEditor::class, ['resource' => 'blog', 'id' => $article->id])->assertSet('form.title', $article->title)->set('form.title', 'Livewire article edit')->call('save')->assertHasNoErrors();
        $this->assertSame('Livewire article edit', $article->fresh()->title);
    }
}
