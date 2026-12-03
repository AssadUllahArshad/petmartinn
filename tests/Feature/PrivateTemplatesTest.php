<?php

namespace Tests\Feature;

use App\Domain\Evidence\TruthPolicy;
use App\Domain\PrivateTemplates\DuplicationAudit;
use App\Domain\PrivateTemplates\PrivateRenderer;
use App\Domain\PrivateTemplates\SafetyPolicy;
use Tests\TestCase;

class PrivateTemplatesTest extends TestCase
{
    public function test_all_private_template_families_match_source_html_modules_and_provenance(): void
    {
        $path = base_path('.runtime/private-templates-source.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private renderer fixture absent');
        }
        $fixture = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        foreach ($fixture['expected']['contexts'] as $index => $context) {
            $actual = app(PrivateRenderer::class)->render($context);
            foreach ($fixture['expected']['previews'][$index] as $key => $value) {
                $this->assertSame(app(TruthPolicy::class)->canonical($value), app(TruthPolicy::class)->canonical($actual[$key]), $index.' '.$key);
            }
        }
    }

    public function test_duplication_audit_matches_source_and_retains_hold_for_repetition(): void
    {
        $path = base_path('.runtime/private-templates-source.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private renderer fixture absent');
        }
        $fixture = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(app(TruthPolicy::class)->canonical($fixture['duplication']), app(TruthPolicy::class)->canonical(app(DuplicationAudit::class)->audit($fixture['expected']['previews'])));
    }

    public function test_safety_guards_preserve_false_unknown_and_private_link_boundaries(): void
    {
        $policy = app(SafetyPolicy::class);
        $this->assertSame('VERIFIED_FALSE', $policy->cellState('VERIFIED', false));
        $this->assertSame('NOT_VERIFIED', $policy->cellState('NOT VERIFIED', 0));
        $this->assertSame('VERIFIED_VALUE', $policy->cellState('VERIFIED', 0));
        $this->assertSame('NOT_VERIFIED', $policy->cellState('VERIFIED', null));
        $this->assertNull($policy->sourceHref('javascript:alert(1)'));
        $this->assertNull($policy->sourceHref('https://user:pass@example.test/'));
        $this->assertNull($policy->internalLink(['state' => 'PLANNED', 'private_file' => './comparison.html']));
        $this->assertNull($policy->internalLink(['state' => 'PRIVATE', 'private_file' => './../secret.html']));
        $this->assertSame('./comparison.html', $policy->internalLink(['state' => 'PRIVATE', 'private_file' => './comparison.html']));
        $record = ['product_id' => 'synthetic', 'cms_status' => 'PUBLISHED', 'affiliate_status' => 'ACTIVE', 'destination' => 'https://merchant.example.test/item?tag=exact%2Fvalue', 'is_demo' => false, 'cta_text' => 'View item'];
        $this->assertNull($policy->resolveCta($record, 'synthetic', null));
        $this->assertNull($policy->resolveCta($record, 'other', 'Disclosure'));
        $this->assertSame($record['destination'], $policy->resolveCta($record, 'synthetic', 'Disclosure')['destination']);
        $this->assertSame('/go/synthetic', $policy->resolveCta($record, 'synthetic', 'Disclosure')['href']);
        foreach (['cms_status' => 'DRAFT', 'affiliate_status' => 'ON_HOLD', 'is_demo' => true, 'destination' => 'javascript:alert(1)'] as $key => $value) {
            $this->assertNull($policy->resolveCta([...$record, $key => $value], 'synthetic', 'Disclosure'));
        }
        $image = ['product_id' => 'synthetic', 'source' => 'https://example.test/image.webp', 'exact_variant' => 'Exact Medium', 'rights_status' => 'LICENSED', 'verification_status' => 'VERIFIED', 'verified_at' => '2026-11-28T12:00:00.000Z', 'source_ids' => ['documented-rights'], 'alt' => 'Exact variant'];
        $this->assertSame($image, $policy->resolveImage($image, 'synthetic', 'Exact Medium', '2026-11-29T12:00:00.000Z'));
        foreach (['rights_status' => 'UNKNOWN', 'source_ids' => [], 'verified_at' => '2027-01-01T00:00:00Z', 'exact_variant' => 'Other size', 'source' => 'javascript:alert(1)'] as $key => $value) {
            $this->assertNull($policy->resolveImage([...$image, $key => $value], 'synthetic', 'Exact Medium', '2026-11-29T12:00:00.000Z'));
        }
    }

    public function test_renderer_rejects_fabricated_brief_and_unsafe_visible_claim(): void
    {
        $path = base_path('.runtime/private-templates-source.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private renderer fixture absent');
        }
        $context = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR)['expected']['contexts'][0];
        $context['brief']['title'] = 'Fabricated recommendation';
        try {
            app(PrivateRenderer::class)->render($context);
            $this->fail('Tampered brief accepted');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('integrity', $exception->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        app(SafetyPolicy::class)->safeText('The safest choice', $context['brief']);
    }
}
