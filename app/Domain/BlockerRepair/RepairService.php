<?php

namespace App\Domain\BlockerRepair;

use App\Domain\Editorial\ResearchLibrary;
use App\Domain\Evidence\CanonicalProductTruth;
use App\Domain\Evidence\TruthPolicy;
use App\Domain\PageBriefs\BriefEngine;
use App\Domain\PilotGate\PilotService;
use App\Domain\PrivateTemplates\DuplicationAudit;
use App\Domain\PrivateTemplates\PreviewService;
use App\Domain\PrivateTemplates\PrivateRenderer;
use App\Domain\PrivateTemplates\SafetyPolicy;
use App\Domain\Suitability\DecisionEngine;
use App\Models\Content;
use App\Models\PageManifest;
use App\Models\Product;

class RepairService
{
    public function __construct(private ResearchLibrary $library, private RepairPolicy $policy, private BriefEngine $briefs, private PrivateRenderer $renderer) {}

    private function read(string $path): mixed
    {
        return json_decode(json_encode($this->library->read($path), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    public function build(string $asOf): array
    {
        $pilot = app(PilotService::class)->build($asOf);
        $run = $this->read('docs/data-governance/2026-11-01/step-9/RUN.json');

        return $this->repair($asOf, $pilot, app(PreviewService::class)->build($run['rendered_at']));
    }

    /** Materialize private research only; never merge receipt facts into canonical observations. */
    public function repair(string $asOf, array $pilot, array $replay): array
    {
        if (app(TruthPolicy::class)->timestamp($asOf) === null) {
            throw new \InvalidArgumentException('Explicit valid repair time required');
        }
        $root = 'docs/data-governance/2026-11-01/';
        $receipts = $this->read($root.'step-15/SOURCE-RETRIEVAL.json');
        $manifests = PageManifest::orderBy('id')->get();
        $content = Content::orderBy('id')->get();
        $products = Product::where('isDemo', false)->orderBy('id')->get();
        $research = $this->read('docs/research/2026-10-22/research-data.json');
        $legacy = $this->read('docs/research/2026-10-30/harness-batch/local-readiness/RECONCILIATION.json');
        $text = json_decode(file_get_contents(database_path('schema/blocker-repair-text.json')), true, 512, JSON_THROW_ON_ERROR);
        $norm = fn ($v) => trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($v)));
        $reconciliation = [];
        foreach ($pilot['pages'] as $p) {
            $ctx = collect($replay['contexts'])->first(fn ($c) => $c['brief']['page_id'] === $p['candidate_id']);
            if (! $ctx) {
                throw new \InvalidArgumentException('Missing canonical repair context');
            }
            $old = [];
            foreach ($research['briefPlans'] as $i => $b) {
                if ($norm($b['proposal']['primaryKeyword']) === $norm($p['primary_query'])) {
                    $old[] = ['b' => $b, 'i' => $i];
                }
            }
            $m = $manifests->firstWhere('slug', $p['canonical']['provisional_slug']);
            $draft = $content->firstWhere('id', $ctx['input']['candidate']['reconciliation']['existing_content_id']);
            $reconciliation[] = ['candidate_id' => $p['candidate_id'], 'items' => [
                ['item' => 'planned_owner', 'status' => 'RECOVERED_FROM_EXISTING_PROJECT_FILES', 'value' => $ctx['input']['candidate']['canonical_owner'], 'evidence' => 'STEP-6-PAGE-MANIFEST.json#'.$p['candidate_id']],
                ['item' => 'current_isolated_route_owner', 'status' => $m ? 'LOCALLY_VERIFIED' : 'NOT_REQUIRED_FOR_THIS_PAGE', 'value' => $m?->id, 'evidence' => 'Isolated PageManifest; absent row is not a claim about production', 'reason' => $m ? 'Existing local owner retained' : 'File-only expansion plan; no DB owner row fabricated'],
                ['item' => 'legacy_research_brief', 'status' => $old ? 'RECOVERED_FROM_EXISTING_PROJECT_FILES' : 'EXTERNAL_ORIGINAL_REQUIRED', 'value' => array_map(fn ($x) => ['id' => $x['b']['contentId'], 'title' => $x['b']['title'], 'slug' => $x['b']['proposal']['suggestedSlug']], $old), 'evidence' => array_map(fn ($x) => 'docs/research/2026-10-22/research-data.json#/briefPlans/'.$x['i'], $old)],
                ['item' => 'current_diagnostic_brief', 'status' => 'LOCALLY_VERIFIED', 'value' => $ctx['brief']['page_id'], 'evidence' => 'STEP-8-BRIEFS.json#'.$p['candidate_id']],
                ['item' => 'current_isolated_editorial_draft', 'status' => $draft ? 'LOCALLY_VERIFIED' : 'EXTERNAL_ORIGINAL_REQUIRED', 'value' => $draft?->id, 'evidence' => $draft ? 'Isolated Content#'.$draft->id : 'No corresponding local article body recovered; brief is not an authored article'],
                ['item' => 'current_proposed_slug_intent', 'status' => 'RECOVERED_FROM_EXISTING_PROJECT_FILES', 'value' => ['slug' => $ctx['input']['candidate']['provisional_slug'], 'query' => $ctx['input']['candidate']['primary_query']], 'evidence' => 'STEP-6-PAGE-MANIFEST.json#'.$p['candidate_id']],
                ['item' => 'actual_production_owner_and_collision', 'status' => 'EXTERNAL_ORIGINAL_REQUIRED', 'value' => null, 'evidence' => 'Original production library unavailable'],
            ], 'documentary_mapping' => collect($legacy['primaryPageMappings'])->firstWhere('current_manifest_id', $p['candidate_id']), 'duplicate_risk_changed' => false, 'production_confirmation_required' => true];
        }
        $truths = $products->map(fn ($p) => app(CanonicalProductTruth::class)->get($p->id))->all();
        $facts = function ($id, $key) use ($truths) {
            $t = collect($truths)->firstWhere('product_id', $id);
            $f = collect($t['readiness']['facts'] ?? [])->firstWhere('key', $key);

            return ['value' => $f['value'] ?? null, 'conflict' => $f['conflict'] ?? false, 'source_id' => $f['sourceId'] ?? null, 'observation_id' => $f['observationId'] ?? null, 'verified_at' => $f['verifiedAt'] ?? null];
        };
        $front = $products->first(fn ($p) => str_contains($p->id, 'front-range'));
        $web = $products->first(fn ($p) => str_contains($p->id, 'web-master'));
        if (! $front || ! $web) {
            throw new \RuntimeException('Exact real pair missing');
        }
        $matrix = array_map(function ($attribute) use ($front, $web, $facts) {
            $a = $facts($front->id, $attribute);
            $b = $facts($web->id, $attribute);

            return ['attribute' => $attribute, 'front_range' => $a, 'web_master' => $b, 'status' => $this->policy->comparisonState($a, $b), 'decision_relevance' => in_array($attribute, ['between_sizes_instruction', 'leash_attachment_points'], true) ? 'Documented instruction/configuration difference; not a fit/performance winner' : (in_array($attribute, ['body_coverage_dimensions', 'fit_exclusions', 'comparative_pulling_performance'], true) ? 'Unknown or unsupported; do not infer from imagery/design' : 'Exact stored model/variant source fact; no preference assigned'), 'missing_evidence' => $a['value'] === null || $b['value'] === null ? 'Applicable exact-model evidence or actual independent evaluation; preserve unknown, never infer false' : ''];
        }, $text['attributes']);
        $get = fn ($id) => collect($receipts)->firstWhere('id', 'step15-source-'.$id);
        $supported = fn ($field) => collect(['front', 'web'])->every(fn ($key) => $this->policy->receiptPass($get($key), $field, $asOf));
        $support = ['measurement_landmark' => $supported('girth_landmark'), 'measurement_method' => $this->policy->receiptPass($get('measure'), 'measurement_method', $asOf), 'drying_guidance' => $supported('care_air_dry'), 'manufacturer_repair_route' => $this->policy->receiptPass($get('repair'), 'manufacturer_repair_route', $asOf), 'attachment_definitions' => $supported('attachment_positions')];
        $supplemental = array_map(fn ($f) => ['field' => $f['field'], 'candidate' => $f['candidate'], 'supported' => $support[$f['field']], 'source_ids' => $f['source_ids'], 'value' => $f['value'], 'scope' => $f['scope'], 'status' => $support[$f['field']] ? 'VERIFIED' : 'UNKNOWN', 'canonical_productspec_changed' => false, 'verification_source' => 'DIRECT_MANUFACTURER_RESEARCH_RECEIPT', 'numeric_confidence' => null], $text['supplemental']);
        $gaps = [];
        foreach ($text['gaps'] as $i => $g) {
            $supportedGap = $support[$g['field']] ?? false;
            $f = collect($supplemental)->firstWhere('field', $g['field']);
            $p = collect($pilot['pages'])->firstWhere('candidate_id', $g['candidate']);
            $gaps[] = [...$g, 'support' => $supportedGap, 'gap_id' => 'source15-'.($i + 1), 'before_gap' => true, 'status' => $this->policy->resolveResearchGap(true, $supportedGap), 'preferred_source_priority' => 'MANUFACTURER/MANUAL > OFFICIAL_DISTRIBUTOR > MAJOR_RETAILER > REPUTABLE_SPECIALIST > OTHER', 'existing_sources' => $f['source_ids'] ?? $p['source_ids_available'], 'scope' => 'Atomic research/evidence subgap, not a full Step 13 source or data gate', 'completion' => $supportedGap ? 'RESEARCH_EVIDENCE_VERIFIED' : 'EXTERNAL_EVIDENCE_REQUIRED'];
        }
        $priorities = array_values(array_filter($pilot['pages'], fn ($p) => $p['unblock_priority'] === 'UNBLOCK_FIRST'));
        $e = fn ($v) => app(SafetyPolicy::class)->escape($v);
        $json = fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $hash = fn ($v) => app(DecisionEngine::class)->fingerprint($v);
        $repaired = [];
        foreach ($priorities as $p) {
            $ctx = collect($replay['contexts'])->first(fn ($c) => $c['brief']['page_id'] === $p['candidate_id']);
            $input = [...$ctx['input'], 'generated_at' => $asOf];
            $base = $this->briefs->generateBrief($input);
            if (! $this->briefs->auditBriefFacts($base, $input)) {
                throw new \RuntimeException('Base brief provenance failure');
            }
            $rendered = $this->renderer->render([...$ctx, 'input' => $input, 'brief' => $base, 'rendered_at' => $asOf]);
            $supplementalFacts = array_values(array_filter($supplemental, fn ($f) => $f['candidate'] === $p['candidate_id'] && $f['supported']));
            if ($p['family'] === 'COMPARISON') {
                $moduleHtml = '<table><caption>Exact comparison evidence; unknown is not false</caption><thead><tr><th scope="col">Attribute</th><th scope="col">Front Range</th><th scope="col">Web Master</th><th scope="col">State</th></tr></thead><tbody>'.implode('', array_map(fn ($r) => '<tr><th scope="row">'.$e($r['attribute']).'</th><td>'.$e($r['front_range']['value'] === null ? 'UNKNOWN' : $json($r['front_range']['value'])).'</td><td>'.$e($r['web_master']['value'] === null ? 'UNKNOWN' : $json($r['web_master']['value'])).'</td><td>'.$r['status'].'</td></tr>', $matrix)).'</tbody></table>';
            } else {
                $moduleHtml = '<ul>'.implode('', array_map(fn ($f) => '<li data-field="'.$e($f['field']).'">'.$e($f['value']).' <small>'.$e($f['scope']).'; sources '.$e(implode(', ', $f['source_ids'])).'</small></li>', $supplementalFacts)).'</ul>';
            }
            $section = '<section id="step15-research" data-module="step15-research"><h2>Scoped evidence repair — editor review still required</h2><p>This is private research, not approved article prose or a canonical ProductSpec update. No final recommendation or individual-fit result is established.</p><div class="table-scroll">'.$moduleHtml.'</div></section>';
            $sourceIds = array_values(array_unique(collect($supplementalFacts)->flatMap(fn ($f) => $f['source_ids'])->all()));
            $sourceLinks = '<ul class="source-list">'.implode('', array_map(fn ($id) => '<li><a href="'.$e(collect($receipts)->firstWhere('id', $id)['url']).'" rel="noopener noreferrer">'.$e($id).'</a></li>', $sourceIds)).'</ul>';
            $html = str_replace('</main>', $section.$sourceLinks.'</main>', $rendered['html']);
            if (str_contains($html, 'application/ld+json') || preg_match('~href="/go/~', $html)) {
                throw new \RuntimeException('Private schema/CTA activation forbidden');
            }
            $repaired[] = ['candidate_id' => $p['candidate_id'], 'title' => $p['title'], 'family' => $p['family'], 'brief_version' => 'repair-brief-1.0.0', 'base_generator_version' => $base['generator_version'], 'template_version' => 'repair-preview-1.0.0', 'base_template_version' => $rendered['template_version'], 'generated_at' => $asOf, 'data_change_scope' => $p['family'] === 'COMPARISON' ? 'Materialized full source/unknown comparison matrix from canonical existing facts; no new product fact' : 'New scoped research receipts, never silently merged into canonical product facts', 'base_brief' => $base, 'research_facts' => $supplementalFacts, 'comparison_matrix' => $p['family'] === 'COMPARISON' ? $matrix : [], 'html' => $html, 'preview_hash' => $hash($html), 'base_render' => $rendered, 'source_module' => ['module_id' => 'step15-research', 'state' => 'RENDER', 'reason' => 'Scoped source-backed repair/unknown handling only', 'html' => $section], 'readiness' => $this->policy->readinessAfterRepair(['long_term' => false, 'remaining_nonhuman_critical' => collect($p['critical_blockers'])->filter(fn ($b) => $b['gate'] !== 'EDITORIAL_GATE')->count(), 'editorial_approved' => false, 'owner_approved' => false, 'final_checks_pass' => false]), 'packet_status' => 'EDITOR_PACKET_PARTIAL', 'EDITOR_APPROVED' => false, 'PUBLIC' => false, 'INDEX' => false, 'SITEMAP' => false];
        }
        $amended = array_map(function ($p) use ($repaired) {
            $fresh = collect($repaired)->firstWhere('candidate_id', $p['page_id']);

            return $fresh ? [...$fresh['base_render'], 'modules' => [...$fresh['base_render']['modules'], $fresh['source_module']], 'html' => $fresh['html']] : $p;
        }, $replay['previews']);
        $audit = app(DuplicationAudit::class)->audit($amended);
        $repetition = array_map(fn ($p) => ['candidate_id' => $p['candidate_id'], 'status' => 'STILL_HOLD', 'resolved' => false, 'topic_owner_plan' => $p['repetition'], 'reason' => 'New evidence/ownership scope is not completion of source-reviewed original body and duplication review; no synonym fix', 'new_measurement' => collect($audit)->firstWhere('page_id', $p['candidate_id'])], array_values(array_filter($pilot['pages'], fn ($p) => $p['repetition'] !== null)));
        $conflicts = $this->policy->receiptPass($get('web'), 'between_smaller', $asOf) && $this->policy->receiptPass($get('measure'), 'growing_puppy_larger', $asOf) ? [$text['conflict']] : [];
        $packets = array_map(function ($p) use ($text, $gaps, $conflicts) {
            $labels = collect($text['packet'])->firstWhere('candidate_id', $p['candidate_id']);

            return ['candidate_id' => $p['candidate_id'], 'status' => $p['packet_status'], 'EDITOR_APPROVED' => false, 'facts_allowed' => array_map(fn ($c) => ['claim_id' => $c['claim_id'], 'source_ids' => $c['source_ids'], 'fields' => $c['supporting_fields']], $p['base_brief']['claims_allowed']), 'additional_scoped_research' => array_map(fn ($f) => ['field' => $f['field'], 'source_ids' => $f['source_ids'], 'scope' => $f['scope']], $p['research_facts']), 'claims_blocked' => $p['base_brief']['claims_blocked'], 'unknowns' => array_values(array_filter($gaps, fn ($g) => $g['candidate'] === $p['candidate_id'] && $g['status'] === 'STILL_HOLD')), 'required_interpretation' => $labels['required_interpretation'], 'tradeoffs_requiring_human_judgment' => $labels['tradeoffs_requiring_human_judgment'], 'quick_answer_options_requiring_approval' => $labels['quick_answer_options_requiring_approval'], 'who_for_requires_approval' => $labels['who_for_requires_approval'], 'who_avoid_requires_approval' => $labels['who_avoid_requires_approval'], 'faq_requires_approval' => $p['base_brief']['faq'] ? array_column($p['base_brief']['faq'], 'question') : ['Editor selects genuinely useful questions only after source-backed answers exist'], 'existing_draft_references' => $labels['existing_draft_references'], 'final_approval' => null, 'source_conflicts' => array_values(array_filter($conflicts, fn ($c) => $c['candidate_id'] === $p['candidate_id']))];
        }, $repaired);
        $edgePlan = $this->read($root.'step-10/EDGES.json');
        $reduced = [];
        foreach ($priorities as $p) {
            if ($p['family'] === 'GUIDE' && collect($gaps)->contains(fn ($g) => $g['candidate'] === $p['candidate_id'] && $g['status'] === 'CLOSED_RESEARCH_ONLY')) {
                array_push($reduced, $p['candidate_id'].':DATA_GATE', $p['candidate_id'].':SOURCE_GATE');
            }
        }
        $recheck = array_map(fn ($t) => ['product_id' => $t['product_id'], 'verification_status' => $t['readiness']['verification_status'], 'canonical_observations_unchanged' => true, 'canonical_unknowns_retained' => array_values(array_column(array_filter($t['readiness']['facts'], fn ($f) => $f['value'] === null), 'key')), 'research_only_model_receipts' => array_values(array_column(array_filter($receipts, fn ($r) => str_ends_with($r['id'], str_contains($t['product_id'], 'front-range') ? 'front' : 'web')), 'id'))], $truths);

        return ['repair_version' => RepairPolicy::VERSION, 'reviewed_at' => $asOf, 'priority_repaired' => count($repaired), 'reconciliation' => $reconciliation, 'source_gaps' => $gaps, 'source_gap_metrics' => $this->policy->closureCounts($gaps), 'scope_conflicts' => $conflicts, 'supplemental_research' => $supplemental, 'comparison_matrix' => $matrix, 'product_truth_recheck' => $recheck, 'repairs' => $repaired, 'editor_packets' => $packets, 'repetition' => $repetition, 'link_graph' => ['source' => 'Step 10 role ownership/edges retained; no role-owner change requires a new edge', 'edges' => count($edgePlan), 'public_renderable' => collect($edgePlan)->where('PUBLIC_LINK_ELIGIBLE', true)->count(), 'changed_edges' => 0, 'all_activation_held' => true], 'blocker_metrics' => ['before' => 93, 'closed' => 0, 'reduced' => count($reduced), 'unchanged' => 93 - count($reduced), 'new' => 0, 'new_research_conflicts' => count($conflicts), 'reduced_blocker_ids' => $reduced, 'meaning' => 'Research subrequirements evidenced; same full QA gates remain blocked. Known prior facts and renamed blockers are not counted closed.'], 'readiness' => array_map(fn ($p) => ['candidate_id' => $p['candidate_id'], 'status' => $p['state'] === 'LONG_TERM_HOLD' ? 'LONG_TERM_HOLD' : 'BLOCKED_CRITICAL', 'source_qa_decision' => $p['qa_decision'], 'publication_eligible' => false, 'index_eligible' => false, 'provisional_step16_eligible' => false, 'source_gate_research_reduced' => in_array($p['candidate_id'].':SOURCE_GATE', $reduced, true)], $pilot['pages']), 'global_pilot_state' => 'NO_GO_REMAINS', 'PILOT_COHORT_SIZE' => 0, 'step16_eligible' => 0, 'remaining_blocker_categories' => 13 + (count($conflicts) ? 1 : 0)];
    }
}
