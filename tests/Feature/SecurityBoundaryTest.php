<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Content;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class SecurityBoundaryTest extends TestCase
{
    use DatabaseTransactions;

    public function test_real_request_forgery_middleware_rejects_missing_tokens_before_mutation(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $environment = app()->environment();
        app()->instance('env', 'local');
        try {
            $this->postJson('/api/admin/blog', ['title' => 'Synthetic missing CSRF', 'slug' => 'synthetic-missing-csrf'])->assertStatus(419);
            $this->assertDatabaseMissing('Content', ['slug' => 'synthetic-missing-csrf']);
            $token = str_repeat('fixture-token-', 4);
            $this->withSession(['_token' => $token])->withHeader('X-CSRF-TOKEN', $token)->postJson('/api/admin/blog', ['title' => 'Synthetic valid CSRF', 'slug' => 'synthetic-valid-csrf'])->assertOk();
        } finally {
            app()->instance('env', $environment);
        }
    }

    public function test_private_headers_payload_bounds_and_malformed_json_do_not_leak_or_write(): void
    {
        $this->get('/admin/login')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Frame-Options', 'DENY')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->actingAs(AdminUser::factory()->owner()->create());
        $this->call('POST', '/api/admin/blog', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{invalid')->assertStatus(400)->assertDontSee('SQLSTATE');
        $this->call('POST', '/api/admin/blog', [], [], [], ['CONTENT_TYPE' => 'application/json'], str_repeat(' ', 1000001))->assertStatus(413);
        $this->postJson('/api/admin/blog', ['title' => 'Synthetic executable URL', 'slug' => 'synthetic-executable-url', 'blocks' => [['type' => 'link', 'text' => 'Injected', 'url' => 'javascript:alert(1)']]])->assertStatus(400);
        $this->assertDatabaseMissing('Content', ['slug' => 'synthetic-executable-url']);
    }

    public function test_visible_editorial_text_is_escaped_without_changing_its_stored_content(): void
    {
        $text = '<script>window.syntheticInjection=true</script> & exact text';
        $content = Content::factory()->create(['status' => 'PUBLISHED', 'blocks' => [(object) ['type' => 'paragraph', 'text' => $text]]]);
        $response = $this->get('/blog/'.$content->slug)->assertOk();
        $response->assertDontSee('<script>window.syntheticInjection=true</script>', false)->assertSee('&lt;script&gt;window.syntheticInjection=true&lt;/script&gt;', false);
        $this->assertSame($text, $content->fresh()->blocks[0]->text);
    }
}
