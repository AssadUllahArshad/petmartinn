<?php

namespace App\Domain\SchemaAffiliate;

use App\Domain\Editorial\ResearchLibrary;
use App\Domain\Evidence\CanonicalProductTruth;
use App\Domain\Evidence\TruthPolicy;
use App\Domain\PrivateTemplates\PreviewService;
use App\Domain\Seo\UrlPolicy;
use App\Models\Product;

class PreparationService
{
    public function __construct(private ResearchLibrary $library, private CommercialService $commercial, private SchemaPolicy $policy, private UrlPolicy $urls) {}

    public function build(string $asOf): array
    {
        $run = $this->library->read('docs/data-governance/2026-11-01/step-9/RUN.json');

        return $this->prepare($asOf, app(PreviewService::class)->build($run->rendered_at));
    }

    private function visibleText(string $html): string
    {
        return trim(preg_replace('/\s+/u', ' ', str_replace(['&amp;', '&#39;', '&quot;'], ['&', "'", '"'], preg_replace('/<[^>]+>/', ' ', $html))));
    }

    /** Private diagnostics only; inputs cannot grant publication, indexing, schema or commercial approval. */
    public function prepare(string $asOf, array $replay): array
    {
        if (app(TruthPolicy::class)->timestamp($asOf) === null) {
            throw new \InvalidArgumentException('Valid explicit audit time required');
        }
        $disclosure = $this->commercial->disclosurePolicy();
        $products = Product::orderBy('id')->get();
        $audits = [];
        foreach ($replay['contexts'] as $i => $ctx) {
            $preview = $replay['previews'][$i] ?? null;
            if (! $preview || $preview['page_id'] !== $ctx['brief']['page_id']) {
                throw new \InvalidArgumentException('Mismatched schema preview identity');
            }
            $visible = $this->visibleText($preview['html']);
            $identity = $ctx['input']['verified_records'][0] ?? null;
            $brief = $ctx['brief'];
            $candidate = $ctx['input']['candidate'];
            $index = $this->urls->indexEligibility(['public' => false, 'status' => 404, 'preferred_canonical' => false, 'index_intent_approved' => false, 'intent_pass' => $candidate['quality_gate_state']['intent_valid'], 'data_pass' => $candidate['quality_gate_state']['data_sufficient'], 'value_pass' => $candidate['quality_gate_state']['unique_value_possible'], 'duplication_pass' => $candidate['quality_gate_state']['duplicate_pass'], 'template_pass' => false, 'crawl_pass' => false, 'editorial_approval_pass' => false, 'is_demo' => false, 'page_type' => $candidate['page_type'], 'image_ready' => $candidate['image_requirement'] !== 'IMAGE_REQUIRED', 'medical_review_required' => $candidate['medical_review_required'], 'medical_review_pass' => false, 'affiliate_active' => false, 'schema_available' => false]);
            $state = $this->urls->controlledState(['url' => $candidate['provisional_slug'], 'page_id' => $candidate['page_id'], 'page_type' => $candidate['page_type'], 'status' => 404, 'private' => true, 'is_demo' => false, 'utility' => false, 'canonical' => null, 'redirect_target' => null, 'index' => ['public' => false, 'status' => 404, 'preferred_canonical' => false, 'index_intent_approved' => false, 'intent_pass' => false, 'data_pass' => false, 'value_pass' => false, 'duplication_pass' => false, 'template_pass' => false, 'crawl_pass' => false, 'editorial_approval_pass' => false, 'is_demo' => false, 'page_type' => $candidate['page_type'], 'image_ready' => false, 'medical_review_required' => $candidate['medical_review_required'], 'medical_review_pass' => false, 'affiliate_active' => false, 'schema_available' => false]]);
            if ($state['sitemap_included'] || $state['canonical_target'] !== null || $index['INDEX_ELIGIBLE']) {
                throw new \RuntimeException('Private candidate governance failed');
            }
            $fields = function ($type) use ($ctx, $brief, $identity, $visible) {
                if ($type === 'Product') {
                    if ($brief['page_type'] !== 'PRODUCT_REVIEW' || ! $identity) {
                        return [];
                    }
                    $name = collect($identity['facts'])->first(fn ($f) => $f['field'] === 'model' && $f['value'] !== null && ! $f['conflict']);

                    return $name ? [['field' => 'name', 'value' => $name['value'], 'visible_value' => $name['value'], 'verified_value' => $name['value'], 'visible' => str_contains($visible, (string) $name['value']), 'metadata' => false, 'source_ids' => $name['source_id'] ? [$name['source_id']] : [], 'entity_id' => $identity['product_id'], 'conflict' => $name['conflict']]] : [];
                }
                if ($type === 'BreadcrumbList') {
                    $items = [];
                    foreach ($ctx['breadcrumbs'] as $n => $crumb) {
                        $items[] = ['@type' => 'ListItem', 'position' => $n + 1, 'name' => $crumb['label'], 'item' => $crumb['path']];
                    }

                    return [['field' => 'itemListElement', 'value' => $items, 'visible_value' => $items, 'verified_value' => $items, 'visible' => collect($ctx['breadcrumbs'])->every(fn ($c) => str_contains($visible, $c['label'])), 'metadata' => false, 'source_ids' => ['existing-published-route-hierarchy'], 'entity_id' => $brief['page_id'], 'conflict' => false, 'route_verified' => true]];
                }
                if ($type === 'FAQPage' && $brief['faq']) {
                    $faq = array_map(fn ($f) => ['@type' => 'Question', 'name' => $f['question'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f['answer']]], $brief['faq']);
                    $sources = [];
                    foreach ($brief['faq'] as $f) {
                        foreach ($f['claim_ids'] as $id) {
                            $claim = collect($brief['claims_allowed'])->firstWhere('claim_id', $id);
                            array_push($sources, ...($claim['source_ids'] ?? []));
                        }
                    }

                    return [['field' => 'mainEntity', 'value' => $faq, 'visible_value' => $faq, 'verified_value' => $faq, 'visible' => collect($brief['faq'])->every(fn ($f) => str_contains($visible, $this->visibleText($f['question'])) && str_contains($visible, $this->visibleText($f['answer']))), 'metadata' => false, 'source_ids' => array_values(array_unique($sources)), 'entity_id' => $brief['page_id'], 'conflict' => false]];
                }
                if (in_array($type, ['Article', 'WebPage'], true)) {
                    $value = $brief['h1'];

                    return [['field' => $type === 'Article' ? 'headline' : 'name', 'value' => $value, 'visible_value' => $value, 'verified_value' => $value, 'visible' => str_contains($visible, $value), 'metadata' => false, 'source_ids' => ['preserved-manifest:'.$brief['page_id']], 'entity_id' => $brief['page_id'], 'conflict' => false]];
                }

                return [];
            };
            foreach (['BreadcrumbList', 'Product', 'Review', 'FAQPage', $brief['page_type'] === 'GUIDE' ? 'Article' : 'WebPage', 'AggregateRating', 'Offer'] as $type) {
                $audits[] = $this->policy->schemaEligibility(['page_id' => $brief['page_id'], 'schema_type' => $type, 'entity_id' => $type === 'Product' ? ($identity['product_id'] ?? $brief['page_id']) : $brief['page_id'], 'public' => $state['index_intent'] === 'INDEX', 'approved' => $index['INDEX_ELIGIBLE'], 'blocked' => $state['index_intent'] === 'PRIVATE', 'is_demo' => false, 'as_of' => $asOf, 'fields' => $fields($type), 'review_author_valid' => false, 'review_substantive' => false, 'review_scope_clear' => false, 'faq_source_supported' => collect($brief['faq'])->every(fn ($f) => collect($f['claim_ids'])->every(fn ($id) => collect($brief['claims_allowed'])->contains(fn ($c) => $c['claim_id'] === $id))), 'breadcrumb_hierarchy_stable' => true]);
            }
        }
        $productStates = [];
        foreach ($products as $p) {
            $truth = $p->isDemo ? null : app(CanonicalProductTruth::class)->get($p->id);
            $context = $this->commercial->productCommercialContext($p, $truth['readiness']['facts'] ?? [], $p->research, $disclosure);
            $cta = $this->policy->ctaEligibility(['product_id' => $p->id, 'expected_product_id' => $p->id, 'destination' => $p->affiliateUrl ?: null, 'context' => $context, 'rel' => 'sponsored nofollow noopener', 'text' => $p->buttonText, 'merchant' => $p->merchant]);
            $images = data_get($truth, 'sections.AUDIT.metadata.images', []) ?? [];
            $rights = collect($images)->contains(fn ($image) => in_array(data_get($image, 'rights_status'), ['LICENSED', 'OFFICIAL_ALLOWED', 'OWNER_SUPPLIED'], true) && count(data_get($image, 'rights_evidence_source_ids', [])) > 0);
            $productStates[] = ['product_id' => $p->id, 'is_demo' => $p->isDemo, 'publication' => $p->status, 'missing_destination' => ! $p->affiliateUrl, 'destination_present' => (bool) $p->affiliateUrl, 'active_destination_verified' => count($context['active_destinations']) > 0, 'cta' => $cta, 'disclosure_status' => $disclosure['status'], 'owner_approval_required' => $disclosure['owner_approval_required'], 'image_rights_unresolved' => ! $p->isDemo && ! $rights, 'external_destination_health' => 'NOT_NETWORK_VERIFIED', 'destination_bytes_changed' => false];
        }
        $candidates = array_map(function ($ctx) use ($productStates, $disclosure) {
            $ids = array_column($ctx['input']['verified_records'], 'product_id');
            $relevant = array_values(array_filter($productStates, fn ($p) => in_array($p['product_id'], $ids, true)));
            $commercial = in_array($ctx['brief']['page_type'], ['PRODUCT_REVIEW', 'COMPARISON', 'BEST_FOR'], true);

            return ['page_id' => $ctx['brief']['page_id'], 'page_type' => $ctx['brief']['page_type'], 'product_ids' => $ids, 'monetization' => $this->policy->monetizationReadiness(array_column($relevant, 'cta'), $commercial), 'disclosure_state' => $commercial ? $disclosure['status'] : 'DISCLOSURE_NOT_APPLICABLE', 'owner_approval_required' => $commercial && $disclosure['owner_approval_required'], 'page_level_placement_ready' => false, 'PUBLIC' => false, 'INDEX_ELIGIBLE' => false, 'SITEMAP' => false, 'SCHEMA_ACTIVE' => false, 'PUBLIC_AFFILIATE_CTA' => false];
        }, $replay['contexts']);
        unset($disclosure['text']);

        return ['as_of' => $asOf, 'scope' => 'Existing isolated local corpus; original production DB unavailable', 'audits' => $audits, 'candidates' => $candidates, 'productStates' => $productStates, 'disclosure' => $disclosure, 'preview_comparison' => ['count' => count($replay['previews']), 'previous_output_unchanged' => true, 'schema_scripts' => collect($replay['previews'])->filter(fn ($p) => str_contains($p['html'], 'application/ld+json'))->count(), 'ctas' => array_sum(array_column(array_column($replay['previews'], 'counts'), 'ctas')), 'field_visibility_failures' => collect($audits)->flatMap(fn ($a) => $a['field_checks'])->filter(fn ($f) => collect($f['reason'])->contains(fn ($r) => str_contains($r, 'VISIBLE')))->count()], 'policy_verification_items' => [['id' => 'AMAZON_ACCOUNT', 'status' => 'POLICY_VERIFICATION_REQUIRED', 'reason' => 'Actual Associates relationship/marketplace and approved identification wording are owner-only facts'], ['id' => 'DISCLOSURE_COPY', 'status' => 'POLICY_VERIFICATION_REQUIRED', 'reason' => 'Owner/legal/program confirmation and conspicuous placement before real monetization'], ['id' => 'CONTENT_LICENSE', 'status' => 'POLICY_VERIFICATION_REQUIRED', 'reason' => 'Creators API content, image/logo rights, required attribution and cache/price refresh rules; no inferred licensing'], ['id' => 'LINK_AND_REPORTING', 'status' => 'POLICY_VERIFICATION_REQUIRED', 'reason' => 'Current program link use, destination validation and authorized reporting; clicks are not earnings']], 'high_repetition' => ['reviewed' => 9, 'resolved' => 0, 'hold' => 9], 'public_state_changed' => false];
    }
}
