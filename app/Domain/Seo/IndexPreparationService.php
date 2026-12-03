<?php

namespace App\Domain\Seo;

use App\Domain\Editorial\ResearchLibrary;
use App\Domain\Editorial\SourceContract;
use App\Domain\Evidence\TruthPolicy;
use App\Models\Content;
use App\Models\PageManifest;
use App\Models\SiteSetting;

class IndexPreparationService
{
    public function __construct(private ResearchLibrary $library, private UrlPolicy $urls, private ContentPath $paths) {}

    private function read(string $path): mixed
    {
        return json_decode(json_encode($this->library->read($path), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    public function build(string $asOf): array
    {
        if (app(TruthPolicy::class)->timestamp($asOf) === null) {
            throw new \InvalidArgumentException('Valid explicit planning time required');
        }
        $base = 'docs/data-governance/2026-11-01/';
        $candidates = $this->read('STEP-6-PAGE-MANIFEST.json');
        $briefs = $this->read('STEP-8-BRIEFS.json');
        $risk = $this->read($base.'step-9/DUPLICATION.json');
        $merged = $this->read($base.'step-10/MERGED-OWNERS.json');
        $legacy = $this->read($base.'step-10/CURRENT-SITE-CRAWL.json');
        $content = Content::with('manifest')->orderBy('id')->get();
        $manifests = PageManifest::count();
        $setting = SiteSetting::first();
        $proofs = [];
        foreach ($candidates as $c) {
            $brief = collect($briefs)->firstWhere('page_id', $c['page_id']);
            if (! $brief) {
                throw new \RuntimeException('Missing preserved candidate brief');
            }
            $repetition = collect($risk)->firstWhere('page_id', $c['page_id']);
            $index = $this->urls->indexEligibility(['public' => false, 'status' => 404, 'preferred_canonical' => false, 'index_intent_approved' => false, 'intent_pass' => $c['quality_gate_state']['intent_valid'], 'data_pass' => $c['quality_gate_state']['data_sufficient'], 'value_pass' => $c['quality_gate_state']['unique_value_possible'], 'duplication_pass' => $c['quality_gate_state']['duplicate_pass'], 'template_pass' => false, 'crawl_pass' => false, 'editorial_approval_pass' => false, 'is_demo' => false, 'page_type' => $c['page_type'], 'image_ready' => $c['image_requirement'] !== 'IMAGE_REQUIRED', 'medical_review_required' => $c['medical_review_required'], 'medical_review_pass' => false, 'affiliate_active' => false, 'schema_available' => false]);
            $state = ['url' => $c['provisional_slug'], 'page_id' => $c['page_id'], 'page_type' => $c['page_type'], 'state_type' => 'PRIVATE_CANDIDATE', 'index_intent' => 'PRIVATE', 'canonical_target' => null, 'redirect_target' => null, 'robots_meta' => 'noindex,follow', 'crawl_policy' => 'NOT_APPLICABLE', 'sitemap_included' => false, 'reason' => ['No public route activation', 'Brief '.$brief['brief_status'], ...$index['hold_reasons']], 'review_status' => 'HOLD', 'method_version' => $this->urls->reference()['methodVersion'], 'http_status' => 404, 'facet_classification' => null];
            app(SourceContract::class)->parse((object) $state, $this->urls->reference()['schema']);
            $proofs[] = ['page_id' => $c['page_id'], 'state' => $state, 'PUBLIC' => false, 'INDEX_ELIGIBLE' => $index['INDEX_ELIGIBLE'], 'SITEMAP_INCLUDED' => $this->urls->sitemapEligibility(['public' => false, 'status' => 404, 'index_eligible' => $index['INDEX_ELIGIBLE'], 'noindex' => true, 'canonical_self' => false, 'redirect' => false, 'private' => true, 'is_demo' => false, 'state_type' => 'PRIVATE_CANDIDATE']), 'PUBLIC_INTERNAL_LINKS' => false, 'MONETIZATION_READY' => $index['MONETIZATION_READY'], 'gates' => $index['gates'], 'repetition' => $repetition['status'] ?? 'REVIEW_REQUIRED'];
        }
        $owners = $content->map(fn ($c) => ['intent' => data_get($c->seo, 'primaryKeyword') ?? $c->title, 'preferred_owner' => $c->manifest?->id ?? $c->id, 'alternate' => $this->paths->path($c), 'relationship' => 'EXISTING_CONTENT_OWNER', 'action' => $c->status === 'PUBLISHED' ? 'PRESERVE_EXISTING_OWNER_AND_META' : 'PRIVATE_NO_PUBLIC_CANONICAL', 'reason' => 'Route existence is not index approval; original publication/canonical fields remain unchanged'])->all();
        foreach ($candidates as $c) {
            $owners[] = ['intent' => $c['primary_query'], 'preferred_owner' => $c['canonical_owner'], 'alternate' => $c['provisional_slug'], 'relationship' => 'PRIVATE_MANIFEST_RECONCILIATION', 'action' => 'PRIVATE_NO_PUBLIC_CANONICAL', 'reason' => 'Provisional path only; no public canonical URL is emitted'];
        }
        foreach ($merged as $m) {
            $owners[] = ['intent' => $m['provisional_canonical_query'], 'preferred_owner' => $m['provisional_canonical_query'], 'alternate' => implode(' | ', $m['queries']), 'relationship' => 'LEXICAL_SAME_INTENT', 'action' => 'MERGE_RESEARCH_ONLY_NO_NEW_ROUTE', 'reason' => 'One intent owner; alternate query strings are not invented URLs'];
        }
        foreach (RedirectPolicy::ALIASES as $from => $to) {
            $owners[] = ['intent' => 'Legacy route '.$from, 'preferred_owner' => $to, 'alternate' => $from, 'relationship' => 'PERMANENT_LEGACY_MOVE', 'action' => 'PRESERVE_301', 'reason' => 'Working exact existing mapping; do not substitute canonical for redirect'];
        }
        $legacyReview = [];
        foreach (array_values(array_filter($legacy['repairs'], fn ($r) => $r['legacy_demo_content'])) as $i => $r) {
            $legacyReview[] = ['review_id' => 'legacy11-'.($i + 1), 'source' => $r['from'], 'target' => $r['to'], 'classification' => 'NEEDS_PRODUCTION_DB_REVIEW', 'potential_actions' => ['UPDATE_TARGET_IF_VERIFIED_REPLACEMENT', 'REMOVE_LINK_IF_CONFIRMED_DEMO_ONLY'], 'approved_action' => null, 'reason' => 'Local isolated noindex legacy CMS demo; unavailable original library prevents safe deletion/redirect decision', 'no_changes_applied' => true];
        }
        $gates = ['search_demand' => null, 'distinct_intent' => null, 'different_answer' => null, 'inventory_difference' => null, 'verified_data' => null, 'unique_value' => null, 'low_duplication' => null, 'canonical_intent' => null, 'maintainable' => null];
        $cases = [];
        foreach ([['unapproved user filter', true, false, false, false], ['same state ordering', true, false, false, true], ['alternative sort', true, false, true, false], ['empty selection', true, true, false, false], ['unsupported filter', false, false, false, false]] as [$name, $supported, $empty, $sort, $duplicate]) {
            $cases[] = ['name' => $name, 'decision' => $this->urls->facetEligibility(['supported' => $supported, 'empty' => $empty, 'sort' => $sort, 'duplicate' => $duplicate, 'approval_record_id' => null, 'approved_path' => null, 'gates' => $gates])];
        }
        $repetition = array_map(function ($r) use ($candidates) {
            $c = collect($candidates)->firstWhere('page_id', $r['page_id']);

            return ['page_id' => $r['page_id'], 'status' => 'HOLD', 'future_intent_action' => ($c['page_type'] ?? null) === 'BEST_FOR' ? 'NO_INDEX_UNTIL_METHOD_AND_PRODUCT_SET_READY' : 'KEEP_DISTINCT_ROLE_PROVISIONAL; SOURCE/UNIQUE_VALUE/ORIGINAL_BODY_REVIEW', 'topic_ownership_may_help' => true, 'merge_decision' => 'UNRESOLVED; no cosmetic fix or canonical-to-hide-weak-content', 'index_separation_resolved' => false];
        }, array_values(array_filter($risk, fn ($r) => $r['status'] === 'HIGH_REPETITION_RISK')));
        $segments = array_map(fn ($family) => ['family' => $family, 'approved_urls' => [], 'public_file_created' => false, 'sitemap_index_needed' => false], ['products', 'reviews', 'best-for', 'comparisons', 'guides', 'categories', 'editorial']);

        return ['sitemapPlan' => $this->urls->prepareSitemapPlan([]), 'proofs' => $proofs, 'canonicalOwners' => $owners, 'legacyReview' => $legacyReview, 'facetCases' => $cases, 'repetition' => $repetition, 'segments' => $segments, 'approvedFacetLandings' => [], 'locationApprovals' => [], 'budgetBandDictionary' => [], 'parameterSourceInventory' => ['PUBLIC_SEARCH' => ['q', 'page'], 'PUBLIC_ARCHIVES' => ['page', 'species'], 'RETIRED_HUB_STORE_KEYS' => ['min', 'max', 'minPrice', 'maxPrice', 'price', 'rating', 'sort', 'brand', 'featured'], 'PROTECTED_ADMIN_AND_AMAZON' => 'Existing authenticated filters remain outside public URL governance', 'AFFILIATE_GO' => 'Exact owner destination and tracking parameters bypass normalization'], 'existingDatabaseCounts' => ['content' => $content->count(), 'manifests' => $manifests, 'setting_records' => $setting ? 1 : 0], 'segmentMapping' => array_map(fn ($c) => ['page_id' => $c['page_id'], 'family' => $this->urls->sitemapSegment($c['page_type'])], $candidates), 'as_of' => $asOf, 'method_version' => $this->urls->reference()['methodVersion']];
    }
}
