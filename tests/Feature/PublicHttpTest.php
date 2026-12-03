<?php

namespace Tests\Feature;

use App\Models\Content;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class PublicHttpTest extends TestCase
{
    use DatabaseTransactions;

    public function test_representative_public_pages_render_real_content_without_private_or_local_canonicals(): void
    {
        foreach (['/', '/reviews', '/comparisons', '/guides', '/dogs', '/cats', '/brands', '/brands/ruffwear', '/search?q=ruffwear', '/pet-health', '/blog', '/about', '/reviews/ruffwear-front-range-harness'] as $path) {
            $r = $this->get($path)->assertOk();
            $r->assertSee('data-eligibility-scope="PUBLIC_SCOPE"', false)->assertDontSee('href="http://localhost', false)->assertDontSee('href="http://127.0.0.1', false);
        }
    }

    public function test_legacy_aliases_and_unsupported_query_states_have_source_statuses(): void
    {
        $this->get('/compare')->assertStatus(301)->assertRedirect('/comparisons');
        $this->get('/buying-guides')->assertStatus(301)->assertRedirect('/guides');
        $this->get('/dogs?brand=old')->assertStatus(301)->assertRedirect('/dogs');
        $this->get('/reviews?unsupported=yes')->assertNotFound()->assertHeader('X-Robots-Tag', 'noindex, follow');
        foreach (['/search?q=ruffwear', '/search?q=%3Cscript%3E', '/search?page=2&q=ruffwear', '/search?utm_source=review&q=ruffwear'] as $path) {
            $this->get($path)->assertOk()->assertSee('noindex, follow')->assertSee('<link rel="canonical" href="https://petsmartinn.com/search">', false);
        }
    }

    public function test_draft_and_unknown_routes_are_unavailable(): void
    {
        $draft = Content::factory()->create(['slug' => 'private-draft-route']);
        $this->get('/blog/'.$draft->slug)->assertNotFound();
        $this->get('/not-a-real-public-route')->assertNotFound();
    }
}
