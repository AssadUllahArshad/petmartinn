<?php

namespace App\Domain\ProductRelationships;

use App\Domain\Editorial\ResearchLibrary;
use App\Domain\Evidence\TruthPolicy;
use App\Domain\Suitability\DecisionEngine;
use App\Domain\Suitability\DecisionService;
use App\Models\Product;

class RelationshipService
{
    public function __construct(private ResearchLibrary $library, private PairEngine $pairs, private RelationshipPolicy $policy, private DecisionEngine $engine, private DecisionService $decisions) {}

    public function build(string $asOf): array
    {
        if (app(TruthPolicy::class)->timestamp($asOf) === null) {
            throw new \InvalidArgumentException('Valid explicit as-of required');
        }
        $base = 'docs/data-governance/2026-10-31/';
        $read = fn ($path) => json_decode(json_encode($this->library->read($path), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $combos = array_values(array_filter($read($base.'step-3/COMBINATIONS.json'), fn ($c) => $c['input']['comparison']));
        $step4 = $read($base.'step-4/COMPARISON-QUALIFICATION.json');
        $manifest = $read('STEP-6-PAGE-MANIFEST.json');
        $oldEdges = $read($base.'step-6/LINK-EDGES.json');
        $comparisons = array_values(array_filter($manifest, fn ($p) => $p['page_type'] === 'COMPARISON'));
        if (count($comparisons) !== 1 || ! $comparisons[0]['entity_a'] || ! $comparisons[0]['entity_b']) {
            throw new \RuntimeException('Retained single exact comparison required');
        }
        $cmp = $comparisons[0];
        $a = $this->decisions->decisionProduct($cmp['entity_a'], $asOf);
        $b = $this->decisions->decisionProduct($cmp['entity_b'], $asOf);
        $reviewFor = fn ($id) => collect($manifest)->first(fn ($p) => $p['page_type'] === 'PRODUCT_REVIEW' && $p['entity_a'] === $id);
        $reviewA = $reviewFor($a['product_id']);
        $reviewB = $reviewFor($b['product_id']);
        $evidence = collect($step4)->firstWhere('query', $cmp['primary_query']);
        if (! $reviewA || ! $reviewB || ! $evidence) {
            throw new \RuntimeException('Both exact retained reviews and pair evidence required');
        }
        $internalPath = collect([$reviewA, $reviewB])->every(fn ($r) => collect($oldEdges)->contains(fn ($e) => $e['from_page_id'] === $r['page_id'] && $e['to_page_id'] === $cmp['page_id'] && $e['relationship_type'] === 'NEXT_DECISION'));
        $actual = $this->pairs->qualifyPair($a, $b, ['as_of' => $asOf, 'query_evidence_urls' => $evidence['query_evidence'], 'archived_comparison_framing' => collect($evidence['query_evidence'])->contains(fn ($u) => preg_match('/vs-|compare|comparisons/i', $u)), 'internal_path_verified' => $internalPath, 'independent_pair_module' => true, 'medical_review_required' => $evidence['professional_review_required'], 'nonexclusive_feature_pair' => false]);
        $ref = $this->policy->reference();
        $text = $ref['text'];
        $hash = fn ($v) => $this->engine->fingerprint($v);
        $queries = array_values(array_unique([$cmp['primary_query'], ...array_column($combos, 'query'), ...array_column($step4, 'query')]));
        $assessments = [];
        foreach ($queries as $query) {
            $c = collect($combos)->firstWhere('query', $query);
            $s = collect($step4)->firstWhere('query', $query);
            $isActual = $query === $cmp['primary_query'];
            $sources = [...($c ? [$base.'step-3/COMBINATIONS.json#'.$c['keyword_id']] : []), ...($s ? [$base.'step-4/COMPARISON-QUALIFICATION.json#'.$query] : []), ...($isActual ? ['STEP-6-PAGE-MANIFEST.json#'.$cmp['page_id'], $base.'step-5/COMPARISON-INPUTS.json'] : [])];
            $professional = ($s['professional_review_required'] ?? false) || ($c['input']['professionalReview'] ?? false);
            $conditional = ($s['kind'] ?? null) === 'EXACT_PRODUCT' && ($s['status'] ?? null) === 'CONDITIONAL_PAIR';
            $decision = ($s['feature_pair_not_exclusive'] ?? false) ? 'SUPPRESS' : ($conditional ? 'CONDITIONAL' : 'INSUFFICIENT_DATA');
            $scope = $isActual ? 'EXACT_VERIFIED_PRODUCTS' : ($conditional ? 'UNRESOLVED_PRODUCT_EXPRESSION' : 'TYPE_OR_FEATURE_EXPRESSION');
            $assessments[] = ['candidate_id' => 'pair-'.substr($hash($query), 0, 16), 'query' => $query, 'scope' => $scope, 'product_a' => $isActual ? $a['product_id'] : null, 'product_b' => $isActual ? $b['product_id'] : null, 'decision' => $isActual ? $actual['decision'] : $decision, 'reason' => $isActual ? implode('; ', $actual['reasons']) : $text['expressionReasons'][$decision], 'scorecard' => $isActual ? $actual['scorecard'] : ['same_job_score' => null, 'buyer_substitution_score' => null, 'feature_overlap_score' => null, 'meaningful_difference_score' => null, 'shared_attribute_coverage' => null, 'query_evidence_score' => count($s['query_evidence'] ?? []) ? 75 : null, 'decision_path_score' => null, 'price_proximity_score_or_null' => null, 'evidence_confidence' => 'LOW', 'weighted_pair_utility' => null], 'buyer_substitution' => $isActual ? $actual['buyer_substitution'] : null, 'shared_attribute_fields' => $isActual ? $actual['shared_attribute_fields'] : [], 'meaningful_differences' => $isActual ? array_column($actual['meaningful_differences'], 'field') : [], 'search_demand_status' => 'SEARCH_DEMAND_UNCONFIRMED', 'price_proximity' => $isActual ? $actual['price_proximity'] : 'UNKNOWN', 'source_ids' => $isActual ? $this->sourceIds($actual['columns']) : [], 'created_from' => $sources, 'missing_evidence' => $isActual ? $actual['missing_evidence'] : ['TWO_EXACT_CURRENT_REAL_ENTITIES', 'SOURCE_BACKED_SHARED_JOB', 'BUYER_SUBSTITUTION_EVIDENCE', 'SHARED_NORMALIZED_FIELDS', 'DECISION_RELEVANT_DIFFERENCES', ...($professional ? ['PROFESSIONAL_REVIEW_REQUIRED'] : [])], 'manual_review_required' => true, 'review_triggers' => $isActual ? $actual['review_triggers'] : ['ENTITY_OR_VARIANT_UNRESOLVED', 'IMPORTANT_FIELDS_MISSING', ...($professional ? ['PROFESSIONAL_REVIEW_REQUIRED'] : [])], 'professional_review_required' => $isActual ? ($s['professional_review_required'] ?? false) : $professional, 'method_version' => $ref['method']['version'], 'verified_at' => null, 'evidence_checked_at' => $asOf, 'unique_modules' => $text['assessments'][$scope]['unique_modules'], 'module_conditions' => $text['assessments'][$scope]['module_conditions'], 'result_hash' => $isActual ? $actual['result_hash'] : $hash(['query' => $query, 'decision' => $decision, 'sources' => $sources, 'asOf' => $asOf, 'method' => $ref['method']['version']])];
        }
        $sourceIds = $this->sourceIds(array_values(array_filter($actual['columns'], fn ($f) => in_array($f['field'], $actual['shared_required_fields'], true))));
        $relationBase = ['evidence' => $actual['shared_required_fields'], 'source_ids' => $sourceIds, 'confidence' => 'MEDIUM', 'verified_at' => null, 'evidence_checked_at' => $asOf, 'created_from' => ['STEP-6-PAGE-MANIFEST.json#'.$cmp['page_id'], $base.'step-4/COMPARISON-QUALIFICATION.json#'.$cmp['primary_query']], 'method_version' => $ref['method']['version'], 'created_at' => $asOf, 'reviewed_at' => null, 'reviewed_by' => null, 'review_status' => 'PENDING_REVIEW', 'review_reason' => null, 'original_result_hash' => $actual['result_hash'], 'evidence_hash' => $hash(['a' => $a, 'b' => $b, 'actual' => $actual['result_hash']]), 'shared_job' => $actual['shared_job'] ?? 'UNVERIFIED', 'key_shared_attributes' => $actual['shared_required_fields'], 'key_differences' => array_column($actual['meaningful_differences'], 'field'), 'limitations' => $text['relationships']['COMPETITOR']['limitations'], 'manual_review_required' => true, 'public_usable' => false];
        $relationships = [];
        if ($actual['decision'] === 'QUALIFIED') {
            $idHash = substr($hash([$a['product_id'], $b['product_id'], $ref['method']['version']]), 0, 16);
            $relationships[] = $this->policy->relationship([...$relationBase, ...$text['relationships']['COMPETITOR'], 'relationship_id' => 'rel7-competitor-'.$idHash, 'product_a' => $a['product_id'], 'product_b' => $b['product_id'], 'relationship_type' => 'COMPETITOR', 'alternative_type' => null, 'direction' => 'UNDIRECTED', 'status' => 'PROPOSED']);
            $handle = collect($b['facts'])->firstWhere('field', 'handle');
            if ($this->pairs->factUsable($handle, $asOf) && $handle['value'] === true) {
                $relationships[] = $this->policy->relationship([...$relationBase, ...$text['relationships']['ALTERNATIVE'], 'relationship_id' => 'rel7-alternative-'.$idHash, 'product_a' => $a['product_id'], 'product_b' => $b['product_id'], 'relationship_type' => 'ALTERNATIVE', 'alternative_type' => 'GENERAL_ALTERNATIVE', 'direction' => 'A_TO_B', 'status' => 'HOLD_DATA', 'evidence' => [...$relationBase['evidence'], 'handle'], 'source_ids' => array_values(array_unique([...$sourceIds, $handle['source_id']]))]);
            }
        }
        $alternativePageChecks = array_map(fn ($p) => $this->policy->alternativesPageReadiness($relationships, $p['product_id'], ['query_or_user_need' => null, 'independent_value' => null, 'source_gate' => null, 'minimum_substitutes' => 2]), [$a, $b]);
        $bestFor = collect($manifest)->firstWhere('page_type', 'BEST_FOR');
        if (! ($bestFor['best_for'] ?? null)) {
            throw new \RuntimeException('Existing held best-for policy required');
        }
        $memberships = array_map(fn ($p) => ['page_id' => $bestFor['page_id'], 'product_id' => $p['product_id'], 'status' => 'HOLD_DATA', 'qualified_member' => false, 'currently_eligible' => false, 'source' => $base.'step-5/BEST-FOR.json', 'missing_evidence' => $bestFor['best_for']['minimum_required_fields'], 'reason' => $text['memberships']['reason'], 'future_relationship_needed' => 'Source-backed fits_use_case under the actual reviewed small-fit method; not created now'], [$a, $b]);
        $reviewRelationships = [];
        foreach ([$reviewA, $reviewB] as $r) {
            $reviewRelationships[] = ['review_page_id' => $r['page_id'], 'product_id' => $r['entity_a'], 'primary_competitors' => array_map(fn ($x) => ['relationship_id' => $x['relationship_id'], 'other_product' => $x['product_a'] === $r['entity_a'] ? $x['product_b'] : $x['product_a'], 'status' => $x['status']], array_values(array_filter($relationships, fn ($x) => $x['relationship_type'] === 'COMPETITOR' && in_array($r['entity_a'], [$x['product_a'], $x['product_b']], true)))), 'qualified_comparisons' => $actual['decision'] === 'QUALIFIED' ? [['page_id' => $cmp['page_id'], 'planning_status' => $cmp['status'], 'pair_qualified' => true, 'page_ready' => false]] : [], 'alternatives' => array_map(fn ($x) => ['id' => $x['relationship_id'], 'product_id' => $x['product_b'], 'status' => $x['status']], array_values(array_filter($relationships, fn ($x) => $x['relationship_type'] === 'ALTERNATIVE' && $x['product_a'] === $r['entity_a']))), 'upgrade_relationships' => [], 'budget_alternatives' => [], 'premium_alternatives' => [], 'related_guides' => array_map(fn ($e) => ['page_id' => $e['to_page_id'], 'reason' => $e['reason']], array_values(array_filter($oldEdges, fn ($e) => $e['from_page_id'] === $r['page_id'] && $e['relationship_type'] === 'SUPPORTING_GUIDE'))), 'category_hub' => $r['parent_page_id'], 'best_for_membership_candidates' => array_values(array_filter($memberships, fn ($m) => $m['product_id'] === $r['entity_a'])), 'next_decision_rationale' => $text['reviewRelationships']['next_decision_rationale']];
        }
        $reconciliation = ['page_id' => $cmp['page_id'], 'result' => match ($actual['decision']) {
            'QUALIFIED' => 'QUALIFIED_KEEP', 'CONDITIONAL' => 'CONDITIONAL_HOLD', 'SUPPRESS' => 'SUPPRESS', default => 'DO_NOT_CREATE'
        }, 'previous_status' => $cmp['status'], 'resulting_status' => $cmp['status'], 'changes_required' => false, 'reason' => $text['manifestReconciliation']['reason'], 'relationship_result' => $actual['decision'], 'ready_for_brief' => false, 'source_manifest_hash' => $hash($manifest), 'all_ten_candidates_unchanged' => true];
        $edgeUpdates = [];
        foreach ($oldEdges as $e) {
            $reviewIds = [$reviewA['page_id'], $reviewB['page_id']];
            if (in_array($e['from_page_id'], $reviewIds, true) && $e['to_page_id'] === $cmp['page_id'] || $e['from_page_id'] === $cmp['page_id'] && in_array($e['to_page_id'], $reviewIds, true)) {
                $edgeUpdates[] = ['edge_key' => $e['from_page_id'].'|'.$e['to_page_id'].'|'.$e['relationship_type'], 'from_page_id' => $e['from_page_id'], 'to_page_id' => $e['to_page_id'], 'change' => 'ADD_PRIVATE_QUALIFICATION_ANNOTATION', 'previous_status' => $e['status'], 'status' => $e['status'], 'pair_result' => $actual['decision'], 'relationship_ids' => array_column($relationships, 'relationship_id'), 'reason' => $text['edgeUpdates']['reason'], 'activation_requirements' => [...$e['activation_requirements'], 'Relationship status VERIFIED with actual review and fresh canonical evidence'], 'public_rendered' => false];
            }
        }
        $guideIds = array_values(array_unique(collect($reviewRelationships)->flatMap(fn ($r) => array_column($r['related_guides'], 'page_id'))->all()));
        $nodes = [['id' => $a['product_id'], 'type' => 'PRODUCT'], ['id' => $b['product_id'], 'type' => 'PRODUCT'], ['id' => $cmp['page_id'], 'type' => 'COMPARISON'], ['id' => $reviewA['parent_page_id'], 'type' => 'CATEGORY'], ['id' => $bestFor['page_id'], 'type' => 'FUTURE_BEST_FOR'], ...array_map(fn ($id) => ['id' => $id, 'type' => 'GUIDE'], $guideIds)];
        $productGraph = array_map(fn ($r) => ['from' => $r['product_a'], 'to' => $r['product_b'], 'type' => $r['relationship_type'] === 'COMPETITOR' ? 'competes_with' : 'alternative_to', 'status' => $r['status'], 'relationship_id' => $r['relationship_id'], 'public_usable' => false], $relationships);
        foreach ([$a, $b] as $p) {
            foreach ([[$cmp['page_id'], 'compared_with'], [$reviewA['parent_page_id'], 'belongs_to_category'], ...array_map(fn ($id) => [$id, 'explained_by'], $guideIds)] as [$to, $type]) {
                $productGraph[] = ['from' => $p['product_id'], 'to' => $to, 'type' => $type, 'status' => 'PROPOSED', 'relationship_id' => null, 'public_usable' => false];
            }
        }
        $this->policy->validateProductGraph($nodes, $productGraph, [$a['product_id'], $b['product_id']]);
        $count = fn ($xs) => $xs ? array_count_values($xs) : (object) [];
        $summary = ['comparisonCandidatesReviewed' => count($assessments), 'step3ComparisonExpressions' => count($combos), 'step4TestedExpressions' => count($step4), 'uniqueExpressionUnion' => count($queries), 'pairDecisions' => $count(array_column($assessments, 'decision')), 'realExactPairsEvaluated' => 1, 'currentStep6Comparison' => $reconciliation['result'], 'productRelationshipsCreated' => count($relationships), 'relationshipStatuses' => $count(array_column($relationships, 'status')), 'alternativesIdentified' => collect($relationships)->where('relationship_type', 'ALTERNATIVE')->count(), 'generalAlternatives' => collect($relationships)->where('alternative_type', 'GENERAL_ALTERNATIVE')->count(), 'useCaseAlternatives' => 0, 'budgetAlternatives' => 0, 'premiumAlternatives' => 0, 'replacementRelationships' => 0, 'alternativesPageCandidates' => 0, 'reviewCandidatesWithQualifiedNextDecision' => collect($reviewRelationships)->filter(fn ($r) => count($r['qualified_comparisons']))->count(), 'reviewTotal' => 2, 'bestForCandidateProductMembershipsAssessed' => count($memberships), 'qualifiedBestForMemberships' => 0, 'plannedGraphEdgesAdded' => 0, 'plannedGraphEdgesAnnotated' => count($edgeUpdates), 'readyForBriefComparisons' => 0, 'readyForBriefAlternatives' => 0, 'remainingBlockerCategoriesForStep8' => 5, 'realProducts' => 2, 'demoProductsExcluded' => Product::where('isDemo', true)->whereIn('id', array_map(fn ($i) => 'demo-product-'.$i, range(0, 7)))->count(), 'actualDemonstrationPairs' => 0, 'productGraphNodes' => count($nodes), 'productGraphEdges' => count($productGraph), 'verifiedRelationships' => 0, 'step6ManifestChanges' => 0, 'newPublicURLs' => 0, 'newArticleBodies' => 0, 'newDatabaseRelationships' => 0, 'newSitemaps' => 0, 'affiliateChanges' => 0];
        $explanation = $text['explanation'];
        $explanation['decisive_attributes'] = $actual['meaningful_differences'];

        return ['summary' => $summary, 'method' => $ref['method'], 'assessments' => $assessments, 'relationships' => $relationships, 'actual' => $actual, 'alternativePageChecks' => $alternativePageChecks, 'alternativesPageCandidates' => [], 'memberships' => $memberships, 'reviewRelationships' => $reviewRelationships, 'manifestReconciliation' => $reconciliation, 'edgeUpdates' => $edgeUpdates, 'nodes' => $nodes, 'productGraph' => $productGraph, 'explanation' => $explanation, 'inputSnapshot' => ['a' => $a, 'b' => $b, 'context' => ['as_of' => $asOf]], 'as_of' => $asOf];
    }

    private function sourceIds(array $columns): array
    {
        return array_values(array_unique(collect($columns)->flatMap(fn ($f) => [$f['a']['source_id'], $f['b']['source_id']])->filter(fn ($id) => $id !== null && $id !== '')->all()));
    }
}
