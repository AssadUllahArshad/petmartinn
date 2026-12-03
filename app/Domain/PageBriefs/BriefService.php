<?php

namespace App\Domain\PageBriefs;

use App\Domain\Editorial\ResearchLibrary;
use App\Domain\Evidence\CanonicalProductTruth;
use App\Domain\Evidence\TruthPolicy;
use App\Domain\PagePlanning\PlanningPolicy;
use App\Domain\ProductRelationships\RelationshipPolicy;
use App\Domain\ProductRelationships\RelationshipService;
use App\Domain\Suitability\DecisionEngine;
use App\Domain\Suitability\DecisionService;
use App\Models\EvidenceSource;
use App\Models\UseCaseMethod;

class BriefService
{
    public function __construct(private ResearchLibrary $library, private BriefEngine $engine, private DecisionService $decisions, private RelationshipService $relationships) {}

    public function build(string $asOf): array
    {
        if (app(TruthPolicy::class)->timestamp($asOf) === null) {
            throw new \InvalidArgumentException('Valid explicit as-of required');
        }
        $read = fn ($path) => json_decode(json_encode($this->library->read($path), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $prior = 'docs/data-governance/2026-10-31/';
        $pages = $read('STEP-6-PAGE-MANIFEST.json');
        foreach ($pages as $page) {
            app(PlanningPolicy::class)->candidate($page);
        }
        $edges = $read($prior.'step-6/LINK-EDGES.json');
        if (count($pages) !== 10 || collect($pages)->where('priority', 'P0')->count() !== 6) {
            throw new \RuntimeException('Preserved ten-candidate diagnostic scope required');
        }
        $productIds = array_values(array_unique(collect($pages)->flatMap(fn ($p) => [$p['entity_a'], $p['entity_b']])->filter(fn ($id) => $id !== null && $id !== '')->all()));
        $products = array_map(fn ($id) => $this->decisions->decisionProduct($id, $asOf), $productIds);
        $sourceIds = array_values(array_unique(collect($products)->flatMap(fn ($p) => array_column($p['facts'], 'source_id'))->filter(fn ($id) => $id !== null && $id !== '')->all()));
        $sources = EvidenceSource::orderBy('id')->get()->filter(fn ($s) => in_array($s->id, $sourceIds, true))->map(fn ($s) => ['id' => $s->id, 'title' => $s->title, 'url' => $s->url, 'sourceType' => $s->sourceType, 'priority' => TruthPolicy::PRIORITY[$s->sourceType] ?? 6, 'verified_at' => $s->verifiedAt?->utc()->format('Y-m-d\TH:i:s.v\Z'), 'status' => $s->status, 'limitations' => $s->notes ?: 'Manufacturer/source documentation; no independent testing or complete suitability verification implied'])->values()->all();
        $methods = UseCaseMethod::where('key', 'like', 'core5-%')->orderBy('id')->get()->map(fn ($m) => ['id' => $m->id, 'version' => $m->version, 'review_status' => data_get($m->definition, 'review_status'), 'scoring_enabled' => data_get($m->definition, 'scoring_enabled'), 'requirements' => data_get($m->definition, 'requirements')])->all();
        $current = $this->relationships->build($asOf);
        $stored = array_map(fn ($r) => app(RelationshipPolicy::class)->relationship($r), $read($prior.'step-7/RELATIONSHIPS.json'));
        $relationships = array_values(array_filter($stored, fn ($r) => collect($current['relationships'])->contains(fn ($x) => $x['relationship_id'] === $r['relationship_id'] && implode('|', $x['evidence']) === implode('|', $r['evidence']))));
        $hubs = $read($prior.'step-6/HUB-AUDIT.json');
        $operational = array_map(function ($id) {
            $truth = app(CanonicalProductTruth::class)->get($id);

            return ['product_id' => $id, 'image_rights_unresolved' => ! $truth['readiness']['image_pass'], 'affiliate_missing' => $truth['sections']['AFFILIATE']['affiliate_url'] === null];
        }, $productIds);
        $inputs = [];
        foreach ($pages as $p) {
            $relevant = $p['entity_a'] ? array_values(array_filter($products, fn ($x) => in_array($x['product_id'], [$p['entity_a'], $p['entity_b']], true))) : ($p['scope'] === 'PILOT' && $p['page_type'] === 'GUIDE' ? $products : []);
            $inputs[] = ['query' => $p['primary_query'], 'intent' => $p['intent'], 'page_candidate_id' => $p['page_id'], 'template_family' => $p['template_family'], 'candidate' => $p, 'verified_records' => $relevant, 'source_records' => $sources, 'relationship_records' => $relationships, 'use_case_records' => $methods, 'existing_page_context' => ['manifest_id' => $p['reconciliation']['existing_manifest_id'], 'content_id' => $p['reconciliation']['existing_content_id'], 'candidate_snapshot_hash' => app(DecisionEngine::class)->fingerprint($p), 'comparison_qualification' => $p['page_type'] === 'COMPARISON' ? ['decision' => $current['actual']['decision'], 'result_hash' => $current['actual']['result_hash'], 'method_version' => $current['actual']['method_version']] : null, 'operational_gaps' => in_array($p['page_type'], ['PRODUCT_REVIEW', 'COMPARISON'], true) ? array_values(array_filter($operational, fn ($o) => in_array($o['product_id'], array_column($relevant, 'product_id'), true))) : []], 'internal_graph_context' => ['pages' => $pages, 'edges' => $edges, 'hubs' => $hubs], 'generated_at' => $asOf, 'diagnostic' => true];
        }
        $briefs = $this->engine->forecastBoilerplate(array_map(fn ($i) => $this->engine->generateBrief($i), $inputs));
        foreach ($briefs as $b) {
            if (! $this->engine->auditBriefFacts($b, collect($inputs)->firstWhere('page_candidate_id', $b['page_id']))) {
                throw new \RuntimeException('Brief factual QA failed');
            }
        }
        $sum = fn ($callback) => array_sum(array_map($callback, $briefs));
        $summary = ['manifestCandidatesProcessed' => count($briefs), 'manifestTotal' => 10, 'pilotP0BriefsGenerated' => collect($pages)->where('priority', 'P0')->count(), 'pilotTotal' => 6, 'statuses' => array_count_values(array_column($briefs, 'brief_status')), 'families' => array_count_values(array_column($briefs, 'page_type')), 'claimsAllowed' => $sum(fn ($b) => count($b['claims_allowed'])), 'claimsBlocked' => $sum(fn ($b) => count($b['claims_blocked'])), 'factualWarnings' => $sum(fn ($b) => count($b['factual_warnings'])), 'unknownFieldsSurfaced' => $sum(fn ($b) => count($b['unknown_fields'])), 'sourceBackedTableRows' => $sum(fn ($b) => collect($b['table_rows'])->filter(fn ($r) => collect($r['cells'])->contains(fn ($c) => $c['status'] === 'VERIFIED'))->count()), 'unverifiedTableValuesPrevented' => $sum(fn ($b) => collect($b['table_rows'])->flatMap(fn ($r) => $r['cells'])->where('status', 'NOT VERIFIED')->count()), 'internalLinkSuggestions' => $sum(fn ($b) => count($b['internal_links'])), 'publiclyRenderableNow' => 0, 'plannedPrivateOnly' => $sum(fn ($b) => count($b['internal_links'])), 'uniqueValuePasses' => collect($briefs)->filter(fn ($b) => $b['qa_gates']['unique_value_pass'] === 'PASS')->count(), 'highBoilerplateRiskBriefs' => collect($briefs)->filter(fn ($b) => $b['boilerplate_forecast']['risk'] === 'HIGH')->count(), 'productReviewsReady' => collect($briefs)->where('page_type', 'PRODUCT_REVIEW')->where('brief_status', 'BRIEF_READY')->count(), 'comparisonBriefsReady' => collect($briefs)->where('page_type', 'COMPARISON')->where('brief_status', 'BRIEF_READY')->count(), 'guideBriefsReady' => collect($briefs)->where('page_type', 'GUIDE')->where('brief_status', 'BRIEF_READY')->count(), 'bestForBriefsReady' => collect($briefs)->where('page_type', 'BEST_FOR')->where('brief_status', 'BRIEF_READY')->count(), 'contentGenerationAllowed' => collect($briefs)->filter(fn ($b) => $b['handoff']['content_generation_allowed'])->count(), 'editorialReviewRequired' => count($briefs), 'remainingBlockerCategoriesForStep9' => 5, 'manualOverrides' => 0, 'newArticleBodies' => 0, 'publicURLsCreated' => 0, 'databaseWrites' => 0, 'rankedProducts' => 0, 'demoProductsUsed' => 0];

        return ['briefs' => $briefs, 'inputs' => $inputs, 'summary' => $summary];
    }
}
