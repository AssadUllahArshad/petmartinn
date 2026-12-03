<?php

namespace App\Domain\PagePlanning;

use App\Domain\Editorial\ResearchLibrary;
use App\Domain\Evidence\FoundationPolicy;
use App\Domain\Evidence\TruthPolicy;
use App\Domain\Seo\ContentPath;
use App\Domain\Suitability\DecisionEngine;
use App\Domain\Suitability\DecisionService;
use App\Models\Category;
use App\Models\Content;
use App\Models\ContentCategory;
use App\Models\PageManifest;
use App\Models\Product;

class PlanBuilder
{
    public function __construct(private PlanningPolicy $policy, private ResearchLibrary $library, private DecisionService $decisions, private DecisionEngine $engine) {}

    public function build(string $asOf): array
    {
        $now = app(TruthPolicy::class)->timestamp($asOf);
        if ($now === null) {
            throw new \InvalidArgumentException('Explicit valid as-of timestamp required');
        }
        $ref = $this->policy->reference();
        $step = 'docs/data-governance/2026-10-31/';
        $matrix = array_map(fn ($r) => (array) $r, $this->library->read($step.'step-4/INTENT-MATRIX.json'));
        $pilot = $this->library->read($step.'step-4/PILOT.json');
        $pairEvidence = $this->library->read($step.'step-4/COMPARISON-QUALIFICATION.json');
        $content = Content::all();
        $manifests = PageManifest::all();
        $categories = Category::all();
        $joins = ContentCategory::all();
        $products = Product::all(['id', 'isDemo', 'status', 'brandId']);
        $truths = [$this->decisions->decisionProduct($ref['front']), $this->decisions->decisionProduct($ref['web'])];
        if (collect($truths)->contains(fn ($t) => $t['is_demo'])) {
            throw new \InvalidArgumentException('Real canonical products only');
        }
        $comparison = ['product_ids' => [$ref['front'], $ref['web']], 'as_of' => $asOf, 'columns' => $this->engine->comparisonInputs($truths[0], $truths[1], $asOf), 'publication_ready' => false, 'ranking' => []];
        $research = $this->library->read('docs/research/2026-10-22/research-data.json');
        $expansion = $this->library->read('docs/research/2026-10-22/expansion-data.json');
        $roadmap = $this->library->read('docs/research/2026-10-22/phase-1-roadmap.json');
        $legacy = $this->library->read('docs/research/2026-10-30/recovery/RECOVERED-LEGACY-REFERENCES.json');
        $briefs = [...$research->briefPlans, ...$expansion->newBriefs, ...collect($legacy)->flatMap(fn ($section) => array_values(array_filter($section->rows, fn ($row) => (bool) data_get($row, 'title'))))->all()];
        $unique = [];
        foreach ($briefs as $index => $brief) {
            $key = data_get($brief, 'id') ?? data_get($brief, 'contentId') ?? 'ref-'.$index;
            $unique[$key] = $brief;
        }$briefs = array_values($unique);
        $known = function (string $id, string $key) use ($truths, $now) {
            $f = collect(collect($truths)->firstWhere('product_id', $id)['facts'] ?? [])->firstWhere('field', $key);

            return $f && $f['value'] !== null && in_array($f['value_state'], ['KNOWN', 'VERIFIED_TRUE', 'VERIFIED_FALSE'], true) && ! $f['conflict'] && $f['source_id'] !== null && $f['source_priority'] !== null && $f['source_priority'] <= 2 && ($f['confidence'] ?? 0) >= .8 && ! in_array($f['source_status'], ['STALE', 'BLOCKED'], true) && app(TruthPolicy::class)->fresh($f['source_verified_at'], 365 * 86400000, $now) && in_array(app(FoundationPolicy::class)->freshness($f['verified_at'], $f['field'], $f['valid_until'], $now), ['CURRENT', 'AGING'], true);
        };
        $path = function ($c) use ($manifests) {
            return app(ContentPath::class)->path((object) ['type' => $c->type, 'slug' => $c->slug, 'species' => $c->species, 'manifest' => $manifests->firstWhere('contentId', $c->id)]);
        };
        $pages = [];
        $reconciliation = [];
        foreach ($ref['configs'] as $config) {
            $c = $config;
            $group = collect($matrix)->firstWhere('query_owner', $c['query']);
            if (! $group || $group['data_status'] !== 'INTENT_VALID_HOLD_DATA' || in_array($group['decision'], ['MERGE', 'DO_NOT_CREATE'], true)) {
                throw new \InvalidArgumentException('Candidate not independently intent valid');
            }
            if ($c['scope'] === 'PILOT' && ! collect($pilot)->contains(fn ($p) => $p->query === $c['query'] && $p->intent_group_id === $group['group_id'])) {
                throw new \InvalidArgumentException('Pilot mismatch');
            }
            if ($c['family'] === 'COMPARISON' && ! collect($pairEvidence)->contains(fn ($p) => $p->query === $c['query'] && $p->status === 'QUALIFIED_PAIR')) {
                throw new \InvalidArgumentException('Unsupported pair');
            }
            $old = isset($c['manifest']) ? $manifests->firstWhere('id', $c['manifest']) : null;
            if (isset($c['manifest']) && ! $old) {
                throw new \InvalidArgumentException('Missing existing manifest');
            }if ($old && $old->slug !== $c['slug']) {
                throw new \InvalidArgumentException('Preserve existing slug');
            }$oldContent = $old?->contentId ? $content->firstWhere('id', $old->contentId) : null;
            $pageId = $old?->id ?? 'step6-'.$group['group_id'];
            $fields = array_values(array_unique([...$c['required'], ...$c['optional']]));
            $available = [];
            foreach ($fields as $field) {
                if ($c['family'] === 'COMPARISON') {
                    if ($field === 'both_exact_entities' && collect($truths)->every(fn ($t) => $known($t['product_id'], 'exact_product_name'))) {
                        $available[] = $field;
                    }
                    if ($field === 'shared_attributes_verified' && collect($comparison['columns'])->filter(fn ($x) => $x['a']['label'] === 'VERIFIED' && $x['b']['label'] === 'VERIFIED')->count() >= 2) {
                        $available[] = $field;
                    }
                    if ($field === 'meaningful_differences_verified' && collect($comparison['columns'])->contains(fn ($x) => $x['a']['label'] === 'VERIFIED' && $x['b']['label'] === 'VERIFIED' && json_encode($x['a']['value']) !== json_encode($x['b']['value']))) {
                        $available[] = $field;
                    }
                } elseif (isset($c['entity']) ? $known($c['entity'], $field) : $c['scope'] === 'PILOT' && collect($truths)->contains(fn ($t) => $known($t['product_id'], $field))) {
                    $available[] = $field;
                }
            }
            $required = [...$c['required'], 'original_library_reconciliation'];
            $missing = array_values(array_diff($required, $available));
            $sourceTruths = isset($c['entity']) ? array_values(array_filter($truths, fn ($t) => in_array($t['product_id'], [$c['entity'], $c['other'] ?? null], true))) : ($c['scope'] === 'PILOT' ? $truths : []);
            $facts = collect($sourceTruths)->flatMap(fn ($t) => array_values(array_filter($t['facts'], fn ($f) => $known($t['product_id'], $f['field']))))->all();
            $relevant = array_values(array_filter($facts, fn ($f) => in_array($f['field'], $fields, true) || $c['family'] === 'COMPARISON'));
            $image = $c['family'] === 'PRODUCT_REVIEW' ? 'IMAGE_REQUIRED' : 'NO_PRODUCT_IMAGE_REQUIRED';
            $gates = ['intent_valid' => true, 'data_sufficient' => count($missing) === 0, 'entity_distinct' => isset($c['entity']) ? true : null, 'serp_supported' => null, 'unique_value_possible' => true, 'duplicate_pass' => null, 'source_coverage_pass' => false, 'freshness_pass' => $relevant ? true : null, 'medical_review_required' => false, 'comparison_qualified' => $c['family'] === 'COMPARISON' ? true : null, 'image_required' => $image === 'IMAGE_REQUIRED', 'image_rights_pass' => $image === 'IMAGE_REQUIRED' ? false : null, 'editorial_review_pass' => false, 'eligible_for_brief' => false];
            if ($c['family'] === 'GUIDE') {
                $gates['entity_distinct'] = true;
            }
            $bestFor = $c['family'] === 'BEST_FOR' ? array_replace($ref['bestForTemplate'], ['currently_verified_products' => collect($truths)->filter(fn ($t) => $known($t['product_id'], 'exact_product_name'))->count(), 'currently_eligible_products' => 0, 'minimum_required_fields' => $c['required']]) : null;
            $rec = ['action' => $old ? 'REWORK_EXISTING' : 'NEW_CANDIDATE', 'existing_manifest_id' => $old?->id, 'existing_content_id' => $oldContent?->id, 'existing_url' => $old?->slug, 'research_references' => $group['existing_brief_references'], 'decision' => 'HOLD', 'rationale' => $old ? 'Continue the existing private canonical owner and retained slug; no duplicate CMS record or body generated. Original-library/semantic reconciliation still required.' : 'One planning owner for the validated distinct job; extend its existing research references rather than creating a new brief. Original-library/body review remains required.'];
            $derived = $this->policy->pageEligibility(['page_type' => $c['family'], 'missing_critical_fields' => $missing, 'quality_gate_state' => $gates, 'best_for' => $bestFor, 'reconciliation' => $rec]);
            $hold = ['ORIGINAL_LIBRARY_AND_FULL_BRIEF_RECONCILIATION_REQUIRED', 'LOCALIZED_RANKED_SERP_UNCONFIRMED', 'SOURCE_SCOPE_AND_EDITORIAL_REVIEW_REQUIRED', ...array_map(fn ($f) => 'MISSING:'.$f, $missing), ...($image === 'IMAGE_REQUIRED' ? ['IMAGE RIGHTS UNRESOLVED'] : []), ...($bestFor ? ['NO_READY_SMALL_FIT_METHOD_OR_ELIGIBLE_PRODUCT_SET'] : [])];
            $module = ['module_id' => $c['module'], 'purpose' => $c['purpose'], 'input_fields' => $c['required'], 'available_inputs' => array_values(array_intersect($available, $c['required'])), 'missing_inputs' => array_values(array_diff($c['required'], $available))];
            $page = ['page_id' => $pageId, 'page_type' => $c['family'], 'status' => $derived['status'], 'priority' => $c['priority'], 'primary_query' => $c['query'], 'secondary_queries' => array_values(array_filter($group['queries'], fn ($q) => $q !== $c['query'])), 'intent_group_id' => $group['group_id'], 'intent' => $group['user_job'], 'user_job' => $c['job'], 'species' => 'DOG', 'product_family' => $c['productFamily'], 'entity_a' => $c['entity'] ?? null, 'entity_b' => $c['other'] ?? null, 'use_case_id' => null, 'feature_id' => null, 'brand_id' => isset($c['entity']) ? $products->firstWhere('id', $c['entity'])?->brandId : null, 'parent_page_id' => $c['parent'], 'provisional_slug' => $c['slug'], 'canonical_owner' => $pageId, 'canonical_intent_owner' => $pageId, 'provisional_canonical_query' => $c['query'], 'preferred_page_family' => $c['family'], 'index_recommendation' => 'CONDITIONAL_FUTURE_INDEX', 'required_data' => $required, 'available_data' => $available, 'missing_critical_fields' => $missing, 'missing_optional_fields' => array_values(array_diff($c['optional'], $available)), 'data_readiness' => $derived['data_readiness'], 'unique_value_types' => match ($c['family']) {
                'COMPARISON' => ['COMPARATIVE', 'SELECTION'],'PRODUCT_REVIEW' => ['COMPARATIVE', 'ORIGINAL'],'BEST_FOR' => ['SELECTION', 'CALCULATED', 'COMPARATIVE'],default => ['ORIGINAL']
            }, 'unique_modules' => [$module], 'template_family' => $c['family'] === 'PRODUCT_REVIEW' ? 'REVIEW_TEMPLATE' : $c['family'].'_TEMPLATE', 'template_version' => 'planned-v1', 'source_requirements' => $c['sources'], 'source_coverage' => ['available_source_ids' => array_values(array_unique(array_filter(array_column($relevant, 'source_id')))), 'available_observation_ids' => array_values(array_unique(array_filter(array_column($relevant, 'observation_id')))), 'missing_requirements' => array_map(fn ($x) => 'REVIEW_REQUIRED: '.$x, $c['sources']), 'provenance_artifact' => $c['scope'] === 'PILOT' ? 'docs/data-governance/2026-10-31/step-6/FACT-INPUTS.json' : null], 'internal_link_parents' => [$c['parent']], 'internal_link_children' => [], 'sibling_candidates' => [], 'comparison_candidates' => [], 'schema_candidate_types' => ['BreadcrumbList', match ($c['family']) {
                'PRODUCT_REVIEW' => 'Review','BEST_FOR' => 'ItemList',default => 'Article'
            }], 'visible_content_requirements' => ['Actual author/reviewer and current source dates', 'Module inputs must be visible, sourced and scoped', 'No fake testing, prices, ratings, performance or safety claims', ...($c['family'] === 'PRODUCT_REVIEW' ? ['Review subject identity and substantive sourced review; no invented rating'] : [])], 'quality_gate_state' => array_replace($gates, ['eligible_for_brief' => $derived['eligible_for_brief']]), 'hold_reasons' => $hold, 'image_requirement' => $image, 'image_status' => $image === 'IMAGE_REQUIRED' ? 'IMAGE RIGHTS UNRESOLVED' : 'NO_PRODUCT_IMAGE_REQUIRED; any original diagram remains optional', 'affiliate_status' => isset($c['entity']) || $c['family'] === 'BEST_FOR' ? 'AFFILIATE_LINK_NEEDED' : 'NO_AFFILIATE_REQUIRED', 'duplicate_risk' => $group['cannibalization_risk'], 'medical_review_required' => false, 'reconciliation' => $rec, 'value_forecast' => ['why_exist' => $c['job'], 'question' => $c['query'], 'distinct_data' => $c['purpose'], 'next_decision' => $c['next']], 'best_for' => $bestFor, 'guide_plan' => isset($c['concept']) ? ['concept' => $c['concept'], 'supports' => [], 'reduces_repetition' => 'Keep this specific explanation in one canonical guide and reference it only when needed by a relevant decision page.', 'distinct_intent' => $c['job']] : null, 'scope' => $c['scope'], 'method_version' => 'manifest-v1', 'created_at' => $asOf, 'updated_at' => $asOf, 'public_route_created' => false, 'schema_rendered' => false];
            $tokens = fn ($v) => array_values(array_unique(array_filter(explode(' ', trim(preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($v, 'UTF-8')))), fn ($w) => strlen($w) > 2 && ! in_array($w, ['dog', 'dogs', 'how', 'the', 'for', 'and', 'best'], true))));
            $target = $tokens($c['query']);
            $overlap = fn ($v) => count(array_intersect($tokens($v), $target));
            $threshold = min(2, count($target));
            $briefHits = collect($briefs)->filter(fn ($b) => $overlap(implode(' ', array_filter([data_get($b, 'title'), data_get($b, 'keyword'), data_get($b, 'slug'), data_get($b, 'proposal.primaryKeyword')]))) >= $threshold)->map(fn ($b) => ['id' => data_get($b, 'id') ?? data_get($b, 'contentId'), 'title' => data_get($b, 'title'), 'keyword' => data_get($b, 'proposal.primaryKeyword') ?? data_get($b, 'keyword'), 'cluster' => data_get($b, 'cluster')])->values()->all();
            $contentHits = $content->filter(fn ($a) => $a->id === $oldContent?->id || $overlap($a->title.' '.$a->slug) >= $threshold)->map(fn ($a) => ['id' => $a->id, 'title' => $a->title, 'url' => $path($a), 'status' => $a->status, 'action' => $a->id === $oldContent?->id ? 'EXISTING_CANONICAL_PRIVATE_ASSET' : 'MANUAL_SCOPE_REVIEW_NOT_AUTOMATIC_MERGE'])->values()->all();
            $manifestHits = $manifests->filter(fn ($m) => $m->id === $old?->id || $overlap($m->primaryKeyword) >= $threshold)->map(fn ($m) => ['id' => $m->id, 'slug' => $m->slug, 'query' => $m->primaryKeyword, 'status' => $m->status, 'action' => $m->id === $old?->id ? 'RECONCILE_SAME_OWNER' : 'REVIEW_OVERLAP_NOT_NEW_PAGE_APPROVAL'])->values()->all();
            $relatedGroups = collect($matrix)->filter(fn ($g) => $g['group_id'] !== $group['group_id'] && $overlap($g['query_owner']) >= $threshold)->map(fn ($g) => ['id' => $g['group_id'], 'query' => $g['query_owner'], 'decision' => $g['decision'], 'data_status' => $g['data_status']])->values()->all();
            $reconciliation[] = ['page_id' => $pageId, 'action' => $rec['action'], 'canonical_owner' => $pageId, 'content_hits' => $contentHits, 'manifest_hits' => $manifestHits, 'research_hits' => $briefHits, 'step4_related_groups' => $relatedGroups, 'cluster_hits' => collect($roadmap->scorecards)->filter(fn ($x) => $overlap($x->name.' '.$x->slug) > 0)->pluck('slug')->values()->all(), 'dimensions' => ['intent' => 'Distinct proposed job; full original-body reconciliation still pending', 'entity' => isset($c['entity']) ? array_values(array_filter([$c['entity'], $c['other'] ?? null])) : 'CONCEPT_SCOPE', 'recommendation' => 'No recommendation set or rank generated', 'data' => $c['required'], 'module' => $c['module']], 'duplicate_pass' => null, 'reason' => $rec['rationale']];
            $pages[] = $this->policy->candidate($page);
        }
        $edges = [];
        foreach ($ref['edgeTemplates'] as $edge) {
            foreach (['from_page_id', 'to_page_id'] as $key) {
                if (is_int($edge[$key])) {
                    $edge[$key] = $pages[$edge[$key]]['page_id'];
                }
            }$edges[] = $edge;
        }$cmp = $pages[2]['page_id'];
        foreach ($pages as &$page) {
            $id = $page['page_id'];
            $page['internal_link_parents'] = array_values(array_unique(array_column(array_filter($edges, fn ($e) => $e['to_page_id'] === $id), 'from_page_id')));
            $page['internal_link_children'] = array_values(array_unique(array_column(array_filter($edges, fn ($e) => $e['from_page_id'] === $id), 'to_page_id')));
            $page['sibling_candidates'] = array_values(array_column(array_filter($pages, fn ($p) => $p['page_id'] !== $id && $p['parent_page_id'] === $page['parent_page_id']), 'page_id'));
            $page['comparison_candidates'] = $page['entity_a'] ? array_values(array_filter([$cmp], fn ($id) => $id !== $page['page_id'])) : [];
            if ($page['guide_plan']) {
                $page['guide_plan']->supports = $page['internal_link_children'];
            }
        }unset($page);
        $hubs = [];
        foreach ($ref['desiredHubs'] as [$name,$url]) {
            $category = $categories->firstWhere('path', $url);
            $childIds = $category ? $joins->where('categoryId', $category->id)->pluck('contentId')->all() : [];
            $id = $category ? 'hub:'.$category->id : 'existing-topic:'.$url;
            $hubs[] = ['page_id' => $id, 'name' => $name, 'existing_path' => $url, 'category_id' => $category?->id, 'architecture' => $category ? 'EXISTING_CATEGORY_RECORD' : 'EXISTING_VIRTUAL_TOPIC_ROUTE', 'classification' => 'EXISTING_NEEDS_UPDATE', 'cms_status' => $category?->status, 'noindex' => $category ? data_get($category->seo, 'noindex') : null, 'published_assigned_content' => $content->filter(fn ($c) => in_array($c->id, $childIds, true) && $c->status === 'PUBLISHED')->pluck('id')->values()->all(), 'planned_children' => array_values(array_column(array_filter($pages, fn ($p) => $p['parent_page_id'] === $id), 'page_id')), 'reason' => 'Existing route/record retained; populated development corpus is not proof of substantive non-demo hub coverage. No new empty hub, content or index change; original-library audit still required.'];
        }
        $graph = $this->policy->validateGraph($pages, $edges, array_column($hubs, 'page_id'));
        $productMap = array_map(fn ($id) => ['product_id' => $id, 'primary_public_review_candidate' => collect($pages)->first(fn ($p) => $p['page_type'] === 'PRODUCT_REVIEW' && $p['entity_a'] === $id)['page_id'], 'secondary_comparison_candidates' => [$cmp], 'best_for_memberships' => [], 'alternative_relationships' => [], 'legacy_product_handling' => 'UNCHANGED; no thin duplicate product URL generated', 'membership_note' => 'Presence in verified entity corpus does not establish small-dog or pulling suitability'], [$ref['front'], $ref['web']]);
        $by = function ($field) use ($pages) {
            $result = [];
            foreach ($pages as $p) {
                $result[$p[$field]] = ($result[$p[$field]] ?? 0) + 1;
            }

            return (object) $result;
        };
        $count = fn ($test) => collect($pages)->filter($test)->count();
        $summary = ['intentGroupsConsidered' => count($matrix), 'intentValidHoldGroupsConsidered' => collect($matrix)->where('data_status', 'INTENT_VALID_HOLD_DATA')->count(), 'manifestCandidates' => count($pages), 'priority' => $by('priority'), 'families' => $by('page_type'), 'statuses' => $by('status'), 'pilotRecords' => $count(fn ($p) => $p['scope'] === 'PILOT'), 'expansionCandidates' => $count(fn ($p) => $p['scope'] === 'EXPANSION'), 'expansionMaximum' => 20, 'existingUrlsReused' => $count(fn ($p) => $p['reconciliation']->action === 'REUSE_EXISTING'), 'existingUrlsReworked' => $count(fn ($p) => $p['reconciliation']->action === 'REWORK_EXISTING'), 'newFutureCandidates' => $count(fn ($p) => $p['reconciliation']->action === 'NEW_CANDIDATE'), 'plannedEdges' => $graph['edges'], 'futureIndexableCandidates' => count($pages), 'withInboundEdge' => $count(fn ($p) => collect($edges)->contains(fn ($e) => $e['to_page_id'] === $p['page_id'])), 'orphanCandidates' => $graph['orphans'], 'bestForCandidates' => $count(fn ($p) => $p['page_type'] === 'BEST_FOR'), 'bestForReady' => 0, 'bestForHold' => $count(fn ($p) => $p['page_type'] === 'BEST_FOR' && $p['status'] === 'HOLD_DATA'), 'dataReady' => $count(fn ($p) => $p['data_readiness'] === 'DATA_READY'), 'eligibleForBrief' => $count(fn ($p) => $p['quality_gate_state']->eligible_for_brief), 'remainingBlockerCategoriesForStep7' => 5, 'existingApplicationPageManifestRows' => $manifests->count(), 'applicationRowsCreated' => 0, 'applicationRowsModified' => 0, 'briefsHistoricalReported' => 348, 'distinctAccessibleBriefReferences' => count($briefs), 'clusterScorecardsReviewed' => count($roadmap->scorecards), 'allOriginalBriefBodiesAvailable' => false, 'originalDatabaseAvailable' => false, 'rankedUSLocaleConfirmed' => false, 'publicUrlsCreated' => 0, 'newArticles' => 0, 'publicLinksRendered' => 0, 'publicSchemaRendered' => 0];
        $sourceHashes = array_map(fn ($file) => ['file' => $file, 'sha256' => $this->library->hash($file)], $ref['sourcePaths']);
        $expansionReview = [];
        foreach ($matrix as $g) {
            if ($g['data_status'] !== 'INTENT_VALID_HOLD_DATA') {
                continue;
            }$page = collect($pages)->firstWhere('intent_group_id', $g['group_id']);
            $expansionReview[] = ['group_id' => $g['group_id'], 'query' => $g['query_owner'], 'page_family' => $g['future_page_family'], 'selected' => $page !== null, 'scope' => $page['scope'] ?? null, 'reason' => $page ? 'Bounded connected pilot/next-tier job with explicit source and data plan' : ($g['decision'] === 'MERGE' ? 'Merged intent; no separate candidate' : ($g['cannibalization_risk'] === 'HIGH_RISK' ? 'High cannibalization; retain original research, no candidate' : (preg_match('/food|chew|arthritis|car |dental|shampoo/', $g['query_owner']) ? 'Nutrition, safety or specialist scope outside this first decision graph' : 'Outside the limited connected first/second-tier graph; no verified exact candidate set or sufficient independent decision data')))];
        }
        $existingCorpus = ['content' => $content->sortBy('id', SORT_STRING)->values()->map(fn ($c) => ['id' => $c->id, 'title' => $c->title, 'status' => $c->status, 'url' => $path($c), 'manifest_id' => $manifests->firstWhere('contentId', $c->id)?->id])->all(), 'manifests' => $manifests->map(fn ($m) => ['id' => $m->id, 'slug' => $m->slug, 'intent' => $m->intentKey, 'primary_query' => $m->primaryKeyword, 'content_id' => $m->contentId])->all(), 'brief_references' => array_map(fn ($b) => array_filter(['id' => data_get($b, 'id') ?? data_get($b, 'contentId'), 'title' => data_get($b, 'title'), 'query' => data_get($b, 'proposal.primaryKeyword') ?? data_get($b, 'keyword'), 'cluster' => data_get($b, 'cluster')], fn ($value, $key) => $key !== 'id' || $value !== null, ARRAY_FILTER_USE_BOTH), $briefs), 'cluster_plans' => array_map(fn ($c) => ['id' => $c->id, 'slug' => $c->slug, 'name' => $c->name], $roadmap->scorecards), 'original_library_reconciliation_complete' => false];

        return ['pages' => $pages, 'edges' => $edges, 'hubs' => $hubs, 'productMap' => $productMap, 'existingCorpus' => $existingCorpus, 'reconciliation' => $reconciliation, 'summary' => $summary, 'sourceHashes' => $sourceHashes, 'expansionReview' => $expansionReview, 'factInputs' => array_map(fn ($t) => ['product_id' => $t['product_id'], 'is_demo' => $t['is_demo'], 'identity_status' => $t['identity_status'], 'facts' => $t['facts']], $truths), 'comparison' => $comparison, 'as_of' => $asOf];
    }
}
