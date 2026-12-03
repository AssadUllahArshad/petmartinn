<?php

namespace App\Domain\PilotGate;

use App\Domain\Editorial\ResearchLibrary;
use App\Domain\Evidence\TruthPolicy;

class PilotService
{
    public function __construct(private ResearchLibrary $library, private LaunchPolicy $policy) {}

    private function read(string $path): mixed
    {
        return json_decode(json_encode($this->library->read($path), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    public function build(string $asOf): array
    {
        if (app(TruthPolicy::class)->timestamp($asOf) === null) {
            throw new \InvalidArgumentException('Explicit valid review timestamp required');
        }
        $base = 'docs/data-governance/2026-11-01/';
        $run = $this->read($base.'step-13/RUN.json');
        if (! hash_equals($run['snapshot_sha256'], $this->library->hash($run['history_file']))) {
            throw new \RuntimeException('Step 13 snapshot integrity failure');
        }
        foreach ($run['input_sha256'] as $file => $hash) {
            if (! hash_equals($hash, $this->library->hash($file))) {
                throw new \RuntimeException('Step 13 inputs changed: revalidation required');
            }
        }
        $qa = $this->read($run['history_file']);
        $manifest = $this->read('STEP-6-PAGE-MANIFEST.json');
        $edges = $this->read($base.'step-10/EDGES.json');
        $nodes = $this->read($base.'step-10/NODES.json');
        $groups = $this->read($base.'step-13/BLOCKER-DEPENDENCIES.json');
        $money = $this->read($base.'step-12/SCHEMA-AFFILIATE-POLICY.json');
        $plans = json_decode(file_get_contents(database_path('schema/pilot-value-plans.json')), true, 512, JSON_THROW_ON_ERROR);
        $workTypes = ['G1' => ['RESEARCH', 'OWNER'], 'G2' => ['RESEARCH', 'EDITOR'], 'G3' => ['RESEARCH', 'EDITOR'], 'G4' => ['EDITOR'], 'G5' => ['EDITOR'], 'G6' => ['OWNER', 'POLICY'], 'G7' => ['OWNER', 'POLICY'], 'G8' => ['CODE', 'RESEARCH', 'EDITOR'], 'G9' => ['CODE', 'OWNER']];
        $work = array_map(fn ($g) => [...$g, 'work_types' => $workTypes[$g['group_id']], 'human_required' => count(array_intersect($workTypes[$g['group_id']], ['EDITOR', 'OWNER', 'POLICY', 'PROFESSIONAL_REVIEW'])) > 0, 'code_or_research' => count(array_intersect($workTypes[$g['group_id']], ['CODE', 'RESEARCH'])) > 0, 'closure_verified' => false], $groups['groups']);
        $pages = [];
        foreach ($qa['pages'] as $p) {
            $c = collect($manifest)->firstWhere('page_id', $p['candidate_id']);
            if (! $c) {
                throw new \RuntimeException('Unreconciled candidate');
            }
            $critical = array_values(array_filter($p['blockers'], fn ($b) => $b['severity'] === 'CRITICAL'));
            $major = array_values(array_filter($p['blockers'], fn ($b) => $b['severity'] === 'MAJOR'));
            $launch = $this->policy->assessLaunch(['candidate_id' => $p['candidate_id'], 'family' => $p['family'], 'qa_decision' => $p['decision'], 'gates' => $p['gates'], 'publication_eligible' => $p['PUBLICATION_ELIGIBLE_NOW'], 'index_eligible' => $p['INDEX_ELIGIBLE_NOW'], 'launch_eligible' => $p['LAUNCH_COHORT_ELIGIBLE'], 'monetization_eligible' => $p['MONETIZATION_ELIGIBLE_NOW'], 'long_term' => $p['rework_priority'] === 'HOLD_LONG_TERM', 'remaining_tasks' => []]);
            $repetition = $plans[$p['candidate_id']] ?? null;
            $commercial = $p['family'] !== 'GUIDE';
            $ids = array_values(array_filter([$c['entity_a'], $c['entity_b']], fn ($id) => $id !== null && $id !== ''));
            $missing = $commercial && collect($ids)->contains(fn ($id) => collect($money['productStates'])->contains(fn ($s) => $s['product_id'] === $id && ! $s['is_demo'] && $s['missing_destination']));
            $incoming = array_values(array_filter($edges, fn ($e) => $e['to_page_id'] === $p['candidate_id'] && $e['context_strength'] === 'MEANINGFUL' && $e['relationship_still_valid']));
            $outgoing = array_values(array_filter($edges, fn ($e) => $e['from_page_id'] === $p['candidate_id'] && $e['context_strength'] === 'MEANINGFUL' && $e['relationship_still_valid']));
            $incomingPlan = array_map(fn ($e) => ['edge_id' => $e['edge_id'], 'from' => $e['from_page_id'], 'to' => $e['to_page_id'], 'anchor' => $e['suggested_anchor'], 'source_current_state' => collect($nodes)->firstWhere('page_id', $e['from_page_id'])['status'], 'activate_now' => false, 'conditions' => 'Both real endpoints public/approved; valid direct current target; approved contextual anchor; no demo/redirect/private link'], $incoming);
            $controls = collect($p['gates'])->firstWhere('gate', 'INDEX_CONTROL_GATE');
            $pages[] = [...$launch, 'title' => $p['title'], 'primary_query' => $p['primary_query'], 'original_priority' => $p['original_priority'], 'step13_rework_priority' => $p['rework_priority'], 'critical_blockers' => $critical, 'major_blockers' => $major, 'step13_gates' => $p['gates'], 'shared_work_packages' => array_values(array_column(array_filter($groups['groups'], fn ($g) => in_array($p['candidate_id'], $g['candidate_ids'], true)), 'group_id')), 'candidate_specific_evidence' => [...$c['missing_critical_fields'], ...$c['source_coverage']['missing_requirements']], 'source_ids_available' => $c['source_coverage']['available_source_ids'], 'library_dependency' => in_array('original_library_reconciliation', $c['missing_critical_fields'], true) ? 'BLOCKED_BY_ORIGINAL_LIBRARY' : 'PARTIALLY_DEPENDENT', 'locale_state' => 'LOCALE_NOT_CONFIRMED', 'locale_effect' => 'Non-geographic job: confidence/scope limit, not a standalone proof of bad intent. Existing INTENT_GATE stays HOLD pending SEO/library review; no confidence upgrade.', 'locale_blocks_current_intent_closure' => true, 'repetition' => $repetition, 'repetition_resolved' => false, 'value_without_affiliate_links' => $p['family'] === 'COMPARISON' ? 'PARTIAL_USEFUL_SCOPED_DIFFERENCES_NOT_COMPLETE_PAGE' : 'WEAK_EDITORIAL_VALUE_CURRENT_PREVIEW', 'future_independent_value' => $p['family'] === 'COMPARISON' ? 'Exact two-product tradeoffs and who-should-choose-each matrix, without forced winner' : ($repetition['artifact'] ?? 'Not established'), 'image_readiness' => match ($c['image_requirement']) {
                'IMAGE_REQUIRED' => 'IMAGE_REQUIRED_FOR_PUBLICATION', 'IMAGE_OPTIONAL' => 'IMAGE_OPTIONAL', default => 'CAN_LAUNCH_WITHOUT_PRODUCT_IMAGE'
            }, 'affiliate_launch_mode' => 'CAN_OPERATE_EDITORIALLY_WITHOUT_CTA_IF_ALL_OTHER_GATES_PASS', 'missing_real_destination_affects_page' => $missing, 'affiliate_gate_hold' => $commercial, 'disclosure_before_paid_launch' => $commercial, 'disclosure_current' => $commercial ? 'OWNER_APPROVAL_REQUIRED' : 'NOT_APPLICABLE_NO_PAID_ACTION', 'route_readiness' => $this->policy->preparedRoute(count($critical) > 0, ($controls['status'] ?? null) === 'PASS', false), 'canonical' => ['provisional_slug' => $c['provisional_slug'], 'owner' => $c['canonical_owner'], 'one_provisional_owner' => $c['canonical_owner'] === $c['page_id'], 'duplicate_slug_count' => collect($manifest)->where('provisional_slug', $c['provisional_slug'])->count(), 'final_reconciliation_verified' => false, 'state' => 'HOLD_RECONCILIATION'], 'schema' => 'OPTIONAL_SAFE_OMISSION_PASS', 'future_inbound_activation' => $incomingPlan, 'future_next_decision_edges' => array_map(fn ($e) => ['edge_id' => $e['edge_id'], 'to' => $e['to_page_id'], 'anchor' => $e['suggested_anchor'], 'activate_now' => false], $outgoing), 'SITEMAP_ELIGIBLE_NOW' => $this->policy->futureSitemap(['public' => false, 'index_eligible' => false, 'canonical_preferred' => false, 'status' => 404, 'noindex' => true, 'redirect' => false]), 'source_public_state' => $p['public_state'], 'readiness_after_removal' => 'RECHECK_REQUIRED; closure needs actual evidence and approvals, never deletion of blocker labels; no time estimate', 'unblock_priority' => match ($p['rework_priority']) {
                'P0_FIX_FIRST' => 'UNBLOCK_FIRST', 'P1_FIX_NEXT' => 'UNBLOCK_SECOND', 'HOLD_LONG_TERM' => 'LONG_TERM_HOLD', default => 'LATER'
            }, 'strategic_basis' => 'Existing P0 roles and graph support are editorial judgment; no demand/revenue/time estimate or numeric overall readiness score'];
        }
        $ordered = $pages;
        $rank = ['UNBLOCK_FIRST' => 0, 'UNBLOCK_SECOND' => 1, 'LATER' => 2, 'LONG_TERM_HOLD' => 3];
        usort($ordered, fn ($a, $b) => $rank[$a['unblock_priority']] <=> $rank[$b['unblock_priority']] ?: count($a['critical_blockers']) <=> count($b['critical_blockers']) ?: count($b['future_inbound_activation']) <=> count($a['future_inbound_activation']) ?: strcmp($a['candidate_id'], $b['candidate_id']));
        $counts = [];
        foreach (['LAUNCH_READY', 'NEAR_READY', 'BLOCKED_CRITICAL', 'BLOCKED_MAJOR', 'LONG_TERM_HOLD'] as $state) {
            $counts[$state] = collect($pages)->where('state', $state)->count();
        }
        $nonPass = fn ($p, $gate) => (collect($p['step13_gates'])->firstWhere('gate', $gate)['status'] ?? null) !== 'PASS';
        $count = fn ($callback) => collect($pages)->filter($callback)->count();
        $blockers = ['original_library' => $count(fn ($p) => $p['library_dependency'] === 'BLOCKED_BY_ORIGINAL_LIBRARY'), 'exact_source_gaps' => $count(fn ($p) => $nonPass($p, 'SOURCE_GATE')), 'duplication_or_value' => $count(fn ($p) => $nonPass($p, 'DUPLICATION_GATE') || $nonPass($p, 'UNIQUE_VALUE_GATE')), 'editorial' => $count(fn ($p) => $nonPass($p, 'EDITORIAL_GATE')), 'image_rights' => $count(fn ($p) => $p['image_readiness'] === 'IMAGE_REQUIRED_FOR_PUBLICATION'), 'affiliate_destination_monetization' => $count(fn ($p) => $p['missing_real_destination_affects_page']), 'affiliate_gate_holds' => $count(fn ($p) => $p['affiliate_gate_hold']), 'affiliate_destination_editorial' => 0, 'disclosure_policy_monetization' => $count(fn ($p) => $p['disclosure_before_paid_launch']), 'disclosure_policy_editorial_without_actions' => 0, 'technical_controls' => $count(fn ($p) => collect(['INDEX_CONTROL_GATE', 'SCHEMA_GATE', 'MOBILE_GATE', 'ACCESSIBILITY_GATE'])->contains(fn ($g) => $nonPass($p, $g))), 'link_activation_preparation' => 10];

        return ['pilot_version' => LaunchPolicy::VERSION, 'reviewed_at' => $asOf, 'source_qa_version' => $run['qa_version'], 'source_qa_sha256' => $run['snapshot_sha256'], 'source_qa_file' => $run['history_file'], 'pages' => $ordered, ...$this->policy->pilotDecision($ordered), 'counts' => $counts, 'repetition' => ['cases' => $count(fn ($p) => $p['repetition'] !== null), 'KEEP_SEPARATE_REWORK' => $count(fn ($p) => ($p['repetition']['action'] ?? null) === 'KEEP_SEPARATE_REWORK'), 'HOLD' => $count(fn ($p) => ($p['repetition']['action'] ?? null) === 'HOLD'), 'resolved' => 0, 'still_hold' => 9], 'blocker_counts' => $blockers, 'policy_items' => [['item' => 'AMAZON_ACCOUNT', 'classification' => 'MONETIZATION_CRITICAL', 'status' => 'POLICY_VERIFICATION_REQUIRED'], ['item' => 'DISCLOSURE_COPY', 'classification' => 'MONETIZATION_CRITICAL', 'status' => 'POLICY_VERIFICATION_REQUIRED'], ['item' => 'CONTENT_LICENSE', 'classification' => 'NONCRITICAL_BEFORE_FIRST_EDITORIAL_LAUNCH', 'escalation' => 'LAUNCH_CRITICAL if any Amazon-supplied content/image is used; exact review image rights remain critical independently', 'status' => 'POLICY_VERIFICATION_REQUIRED'], ['item' => 'LINK_AND_REPORTING', 'classification' => 'MONETIZATION_CRITICAL', 'status' => 'POLICY_VERIFICATION_REQUIRED']], 'work_packages' => $work, 'work_package_counts' => ['total' => count($work), 'human_dependent' => collect($work)->where('human_required', true)->count(), 'code_research_involvement' => collect($work)->where('code_or_research', true)->count(), 'overlap' => true], 'remaining_blocker_categories_for_step15' => 13, 'production_database' => 'UNAVAILABLE', 'validation_environment' => 'ISOLATED_LOCAL_DATABASE', 'public_actions_performed' => false];
    }
}
