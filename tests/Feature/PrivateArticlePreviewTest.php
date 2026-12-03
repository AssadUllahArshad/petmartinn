<?php

namespace Tests\Feature;

use App\Domain\Editorial\PrivatePreviewService;
use App\Domain\Evidence\TruthPolicy;
use App\Models\AdminUser;
use App\Models\Content;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PrivateArticlePreviewTest extends TestCase
{
    use DatabaseTransactions;

    private function normalize(mixed $value): mixed
    {
        $wasObject = is_object($value);
        if ($wasObject) {
            $value = (array) $value;
        }
        if (! is_array($value)) {
            return $value;
        }
        if (isset($value['commercialContext']) && isset($value['research'])) {
            $research = (array) $value['research'];
            $lines = explode("\n", $research['comparisonAttributes']);
            sort($lines, SORT_STRING);
            $research['comparisonAttributes'] = implode("\n", $lines);
            $value['research'] = $research;
        }
        foreach (['sources' => 'id', 'categories' => 'categoryId', 'relatedFrom' => 'toId'] as $key => $order) {
            if (isset($value[$key]) && is_array($value[$key])) {
                usort($value[$key], fn ($a, $b) => strcmp(data_get($a, $order, ''), data_get($b, $order, '')));
            }
        }
        $result = array_map($this->normalize(...), $value);

        return array_is_list($result) && ! $wasObject ? $result : (object) $result;
    }

    public function test_private_allowlist_and_sanitized_article_query_match_source_without_business_writes(): void
    {
        $path = base_path('.runtime/private-article-source.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private article source fixture absent');
        }
        $fixture = json_decode(file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
        $this->travelTo(CarbonImmutable::parse($fixture->asOf));
        $service = app(PrivatePreviewService::class);
        $this->assertNull($service->find('harness-draft-20261030-05'));
        $actor = AdminUser::factory()->create();
        $this->actingAs($actor);
        $before = [];
        foreach (['Content', 'Product', 'AffiliateClick', 'UseCaseEvaluation', 'AuditLog'] as $table) {
            $before[$table] = DB::selectOne('SELECT md5(string_agg(to_jsonb(t)::text, \'\' ORDER BY to_jsonb(t)::text)) AS hash FROM "'.$table.'" t')->hash;
        }
        foreach ($fixture->expected as $row) {
            $actual = $service->find($row->id);
            if ($row->content === null) {
                $this->assertNull($actual);

                continue;
            }
            $expected = $this->normalize($row->content);
            $normalized = $this->normalize($actual);
            foreach ((array) $expected as $key => $value) {
                $this->assertSame(hash('sha256', app(TruthPolicy::class)->canonical($value)), hash('sha256', app(TruthPolicy::class)->canonical(data_get($normalized, $key))), $row->id.'.'.$key);
            }

        }
        foreach ($before as $table => $hash) {
            $this->assertSame($hash, DB::selectOne('SELECT md5(string_agg(to_jsonb(t)::text, \'\' ORDER BY to_jsonb(t)::text)) AS hash FROM "'.$table.'" t')->hash);
        }
        $actor->forceFill(['active' => false])->save();
        $this->assertNull($service->find('harness-draft-20261030-05'));
    }

    public function test_private_http_previews_keep_canonical_identity_and_commercial_holds(): void
    {
        $id = 'harness-draft-20261030-05';
        $this->get('/admin/referral-preview/'.$id)->assertRedirect('/admin/login');
        $this->actingAs(AdminUser::factory()->create());
        $service = app(PrivatePreviewService::class);
        foreach ([$id, 'harness-draft-20261030-07', 'harness-local-20261102-measure', 'master-review-basecamp', 'methodology-private-p27'] as $candidate) {
            $content = $service->find($candidate);
            $before = Content::findOrFail($candidate)->getRawOriginal();
            $response = $this->get('/admin/referral-preview/'.$candidate)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('Cache-Control', 'no-store, private');
            $response->assertSee('Private editorial preview')->assertSee('https://petsmartinn.com'.$service->canonicalPath($content), false)->assertDontSee('application/ld+json', false)->assertDontSee('href="/go/', false);
            $response->assertSee(e(data_get($content, 'seo.h1') ?: $content['title']), false);
            if (count($content['sources'])) {
                $response->assertSee('Sources and references');
            }
            $this->assertSame($before, Content::findOrFail($candidate)->getRawOriginal());
        }
        $this->get('/admin/referral-preview/not-an-approved-preview')->assertNotFound();
        $this->get('/admin/site-preview/compare?category=%2Fdogs%2Fharnesses')->assertStatus(307)->assertRedirect('/release-preview/comparisons?category=%2Fdogs%2Fharnesses');
    }
}
