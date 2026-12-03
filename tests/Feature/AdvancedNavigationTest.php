<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class AdvancedNavigationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_deprecated_preview_alias_and_advanced_page_require_active_authentication(): void
    {
        $this->get('/release-preview')->assertRedirect('/admin/login')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get('/release-preview/reviews/any-old-path')->assertRedirect('/admin/login');
        $this->get('/admin/advanced')->assertRedirect('/admin/login');
        $user = AdminUser::factory()->create();
        $this->actingAs($user)->get('/release-preview/reviews/any-old-path')->assertStatus(307)->assertRedirect('/admin/advanced')->assertHeader('Cache-Control', 'no-store, private');
        $this->get('/admin/advanced')->assertOk()->assertSee('The normal website is the canonical published site.')->assertSee('Open canonical website')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $user->forceFill(['active' => false])->save();
        $this->get('/admin/advanced')->assertRedirect('/admin/login');
    }
}
