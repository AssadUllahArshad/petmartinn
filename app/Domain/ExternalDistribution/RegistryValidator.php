<?php

namespace App\Domain\ExternalDistribution;

use App\Domain\Evidence\TruthPolicy;

class RegistryValidator
{
    public function __construct(private Contracts $contracts, private DistributionPolicy $policy) {}

    private function check(bool $ok, string $message): void
    {
        if (! $ok) {
            throw new \InvalidArgumentException($message);
        }
    }

    private function unique(array $values): void
    {
        $this->check(count(array_unique($values, SORT_STRING)) === count($values), 'Duplicate distribution record ID');
    }

    private function sameIds(array $a, array $b): bool
    {
        sort($a, SORT_STRING);
        sort($b, SORT_STRING);

        return $a === $b;
    }

    private function last(array $rows): ?array
    {
        return $rows ? $rows[array_key_last($rows)] : null;
    }

    public function validateRegistry(mixed $input, ?array $references = null, ?int $asOf = null): array
    {
        $asOf ??= (int) now()->valueOf();
        $r = $this->contracts->parse('registrySchema', $input);
        foreach (['hosts' => 'host_id', 'policy_logs' => 'policy_id', 'opportunities' => 'opportunity_id', 'serp_audits' => 'audit_id', 'experiments' => 'experiment_id', 'merchant_checks' => 'check_id'] as $field => $key) {
            $this->unique(array_column($r[$field], $key));
        }
        $hosts = array_column($r['hosts'], null, 'host_id');
        $opportunities = array_column($r['opportunities'], null, 'opportunity_id');
        $date = fn ($value) => app(TruthPolicy::class)->timestamp($value);
        foreach ($r['hosts'] as $h) {
            $logs = array_values(array_filter($r['policy_logs'], fn ($p) => $p['host_id'] === $h['host_id']));
            $slots = count($this->contracts->reference()['policyTopics']);
            $this->check(count($logs) === $slots && count(array_unique(array_column($logs, 'policy_topic'))) === $slots, 'Each host needs all policy topic slots');
            foreach ($h['policy_evidence_ids'] as $id) {
                $this->check(collect($logs)->contains(fn ($p) => $p['policy_id'] === $id && $p['source_kind'] !== 'UNVERIFIED'), 'Unknown policy evidence');
            }
            if ($h['policy_status'] === 'VERIFIED_CURRENT') {
                $this->check($h['policy_scope_complete'] && collect($logs)->every(fn ($p) => $p['source_kind'] === 'PRIMARY_POLICY' && (bool) $p['policy_url'] && (bool) $p['publisher'] && (bool) $p['date_checked'] && $p['allowed'] !== null && (bool) $p['owner_approval_at']), 'Current host approval requires scoped primary policy evidence and review');
                $this->check(collect($logs)->every(fn ($p) => $p['date_checked'] && $date($p['date_checked']) <= $asOf && $p['next_review_due'] && $date($p['next_review_due']) > $asOf && $p['owner_approval_at'] && $date($p['owner_approval_at']) <= $asOf), 'Current host status cannot use future or expired policy evidence');
            }
        }
        foreach ($r['policy_logs'] as $log) {
            $this->check(isset($hosts[$log['host_id']]), 'Orphan policy record');
            $this->check($log['source_kind'] !== 'UNVERIFIED' || $log['allowed'] === null && $log['date_checked'] === null && $log['policy_url'] === null, 'Unverified policy cannot imply permission or a checked source');
        }
        $decisions = [];
        foreach ($r['opportunities'] as $o) {
            $host = $hosts[$o['host_id']] ?? null;
            $this->check($host !== null, 'Unknown opportunity host');
            $this->check($o['host_policy_status'] === $host['policy_status'], 'Host policy cache drift');
            $this->check(! in_array($o['status'], ['PUBLISHED_EXTERNALLY', 'REMOVED', 'READY_FOR_BRIEF', 'EDITORIAL_REVIEW'], true), 'P1 contains no articles or briefs');
            $decision = $this->policy->evaluateOpportunity($o, $host);
            $this->check($o['status'] === $decision['status'], 'Stored opportunity status differs from current evidence gates');
            $this->check($o['affiliate_link_status'] === $this->policy->affiliateGate($o, $host), 'Affiliate gate mismatch');
            $this->check(count($o['risk']['dimensions']) === count($this->contracts->reference()['riskDimensions']), 'Missing risk dimensions');
            if ($references !== null) {
                foreach ($o['Petsmartinn_related_page_ids'] as $id) {
                    $this->check(in_array($id, $references['contentIds'], true), 'Missing owned page reference');
                }
                foreach ($o['source_ids'] as $id) {
                    $this->check(in_array($id, $references['sourceIds'], true), 'Missing truth source reference');
                }
                foreach ($o['product_spec_ids'] as $id) {
                    $this->check(in_array($references['specSources'][$id] ?? '', $o['source_ids'], true), 'Missing product spec / source binding');
                }
            }
            foreach ($o['recommended_link_targets'] as $link) {
                $this->check(strtolower(parse_url($link['target_url'], PHP_URL_HOST) ?? '') === 'petsmartinn.com', 'Unexpected owned-site target');
                $this->check($link['activation_status'] === 'CONDITIONAL_NOT_PUBLIC', 'No public link activation permitted in P1');
            }
            $decisions[] = ['id' => $o['opportunity_id'], ...$decision];
        }
        foreach ($r['serp_audits'] as $s) {
            $this->check(isset($opportunities[$s['opportunity_id']]), 'Orphan SERP record');
            $this->check((bool) $s['checked_at'] || ! $s['top_result_urls'] && $s['verdict'] === 'HOLD' && $s['dominant_intent'] === null, 'Missing SERP evidence cannot pass');
        }
        foreach ($r['experiments'] as $e) {
            $this->check(isset($opportunities[$e['opportunity_id']], $hosts[$e['host_id']]), 'Orphan experiment');
            $this->check(! $e['article'] && ! $e['publish_date'], 'P1 has no external publication');
            $projection = $this->policy->projectEconomics($e['economics']);
            $this->check($projection['low'] === null && $projection['base'] === null && $projection['high'] === null, 'No forecast is supplied in P1');
        }
        foreach ($r['merchant_checks'] as $m) {
            $this->check(($opportunities[$m['opportunity_id']]['host_id'] ?? null) === $m['host_id'], 'Orphan merchant-surface check');
            $this->check($m['allowed'] === null && ! $m['approved_by'], 'P1 has no merchant approval');
        }
        foreach ($r['pilot']['host_ids'] as $id) {
            $this->check(isset($hosts[$id]), 'Unknown pilot host');
        }
        foreach ($r['pilot']['opportunity_ids'] as $id) {
            $o = $opportunities[$id] ?? null;
            $this->check($o !== null && in_array($o['host_id'], $r['pilot']['host_ids'], true) && ! $o['requires_medical_treatment'], 'Invalid pilot opportunity');
        }

        return ['registry' => $r, 'decisions' => $decisions, 'counts' => ['hosts' => count($r['hosts']), 'policyTopics' => count($r['policy_logs']), 'opportunities' => count($r['opportunities']), 'pilotHosts' => count($r['pilot']['host_ids']), 'pilotArticles' => count($r['pilot']['opportunity_ids']), 'qualified' => collect($decisions)->where('status', 'QUALIFIED')->count(), 'hold' => collect($decisions)->where('status', 'HOLD')->count(), 'rejected' => collect($decisions)->where('status', 'REJECTED')->count()]];
    }

    public function validateP2(mixed $input, array $p1HostIds): array
    {
        $r = $this->contracts->parse('p2RegistrySchema', $input);
        foreach (['hosts' => 'host_id', 'opportunities' => 'opportunity_id', 'serp_audits' => 'id', 'article_examples' => 'id', 'merchant_checks' => 'check_id', 'briefs' => 'opportunity_id'] as $field => $key) {
            $this->unique(array_column($r[$field], $key));
        }
        $this->unique($r['selected_opportunity_ids']);
        $this->unique($r['conditional_shortlist']);
        $this->check($this->sameIds($p1HostIds, array_column($r['hosts'], 'host_id')), 'P1 host inventory mismatch');
        $hosts = array_column($r['hosts'], null, 'host_id');
        $opportunities = array_column($r['opportunities'], null, 'opportunity_id');
        $topics = ['affiliate links', 'sponsored/commercial content', 'self-promotion', 'outbound links', 'AI/automated content', 'spam', 'publication eligibility', 'advertising', 'community/link-dropping', 'newsletter monetization'];
        $dimensions = ['reader_problem_clarity', 'host_audience_fit', 'platform_policy_confidence', 'merchant_compatibility', 'search_intent_clarity', 'SERP_gap', 'unique_value', 'evidence_availability', 'Petsmartinn_complementarity', 'commercial_proximity', 'editorial_effort', 'site_reputation_risk'];
        $briefFields = ['host', 'market', 'reader', 'buying_task', 'constraint', 'outcome', 'primary_query', 'intent', 'article_angle', 'host_audience_reason', 'SERP_gap', 'unique_value', 'verified_data_needed', 'available_verified_data', 'facts_allowed', 'facts_unknown', 'Petsmartinn_link_target', 'proposed_anchor', 'commercial_link_policy', 'affiliate_link_status', 'required_disclosure', 'source_requirements', 'factual_warnings', 'editorial_notes'];
        foreach ($r['hosts'] as $h) {
            $this->check(collect($topics)->every(fn ($t) => (bool) data_get($h['policy_topic_ledger'], $t)), 'Incomplete topic ledger');
            if (in_array($h['host_id'], ['ext-host-quora', 'ext-host-reddit'], true)) {
                $this->check($h['role'] === 'PARTICIPATION_ONLY', 'Community role mismatch');
            }
            if ($h['host_id'] === 'ext-host-pinterest') {
                $this->check($h['role'] === 'VISUAL_DISTRIBUTION_ONLY', 'Pinterest is not long-form');
            }
            if ($h['host_id'] === 'ext-host-ghost-owned') {
                $this->check($h['role'] === 'OWNED_DISTRIBUTION', 'Ghost role mismatch');
            }
        }
        foreach ($r['article_examples'] as $example) {
            $this->check(isset($hosts[$example['host_id']]), 'Unknown example host');
        }
        foreach ($r['opportunities'] as $o) {
            $h = $hosts[$o['host_id']] ?? null;
            $this->check($h !== null, 'Unknown host');
            $this->check($this->policy->evaluateP2Opportunity($o, $h) === $o['decision'] && $o['scorecard']['decision'] === $o['decision'], 'Decision mismatch');
            $this->check(collect($dimensions)->every(fn ($k) => (bool) data_get($o['scorecard']['dimensions'], $k)), 'Incomplete scorecard');
            $this->check(! in_array('REAL_FIRST_HAND_EXPERIENCE', $o['unique_value'], true) || count($o['first_hand_evidence_ids']) > 0, 'Invented first-hand experience');
            foreach ($o['proposed_links'] as $link) {
                $this->check(! $link['enabled'] || $link['record_exists'] && $link['published'] && $link['indexable'] && $link['public_resolution'] === 'VERIFIED', 'Unpublished or unverified link enabled');
            }
            if ($o['serp_id']) {
                $s = collect($r['serp_audits'])->firstWhere('id', $o['serp_id']);
                $this->check($s !== null, 'Unknown SERP reference');
                $this->check($o['qualification']['market_confirmed'] === $s['market_confirmed'] && $o['qualification']['serp_gap_verified'] === $s['gap_verified'], 'SERP qualification mismatch');
                $this->check($s['market_confirmed'] && $s['gap_verified'] || $o['decision'] !== 'QUALIFY' && $s['verdict'] === 'HOLD', 'Unverified USA evidence cannot qualify');
            } else {
                $this->check($o['decision'] !== 'QUALIFY', 'Qualified idea missing SERP audit');
            }
        }
        foreach ($r['merchant_checks'] as $c) {
            $this->check(($opportunities[$c['opportunity_id']]['host_id'] ?? null) === $c['host_id'], 'Merchant surface relationship mismatch');
        }
        foreach ($r['conditional_shortlist'] as $id) {
            $this->check(($opportunities[$id]['decision'] ?? null) === 'HOLD', 'Shortlist must remain unresolved, not a selected brief');
        }
        foreach ($r['selected_opportunity_ids'] as $id) {
            $o = $opportunities[$id] ?? null;
            $this->check(($o['decision'] ?? null) === 'QUALIFY', 'Only QUALIFY may be selected');
            $this->check(! in_array($hosts[$o['host_id']]['role'], ['PARTICIPATION_ONLY', 'VISUAL_DISTRIBUTION_ONLY'], true), 'Invalid long-form host');
            $this->check(collect($r['briefs'])->contains(fn ($b) => $b['opportunity_id'] === $id), 'Selected idea requires structured brief');
        }
        $selectedHosts = array_values(array_unique(array_map(fn ($id) => $opportunities[$id]['host_id'], $r['selected_opportunity_ids'])));
        $this->check(! $r['selected_opportunity_ids'] || count($r['selected_opportunity_ids']) >= 3 && count($selectedHosts) >= 2 && count($selectedHosts) <= 3, 'Pilot size outside requested bounds');
        foreach ($r['briefs'] as $b) {
            $this->check(in_array($b['opportunity_id'], $r['selected_opportunity_ids'], true), 'HOLD/unselected idea cannot have a brief');
            $this->check(! array_diff($briefFields, array_keys($b)), 'Incomplete structured brief');
            $this->check(! array_key_exists('body', $b) && ! array_key_exists('article_body', $b), 'Full article prohibited in P2');
        }

        return ['registry' => $r, 'counts' => ['hostsReviewed' => count($r['hosts']), 'hostStatuses' => [...array_fill_keys(['VERIFIED_ALLOWED', 'VERIFIED_CONDITIONAL', 'RESTRICTED', 'NOT_SUITABLE', 'VERIFY_REQUIRED'], 0), ...array_count_values(array_column($r['hosts'], 'policy_status'))], 'allFourGatePass' => collect($r['hosts'])->filter(fn ($h) => collect($h['gates'])->every(fn ($g) => $g === 'PASS'))->count(), 'examples' => count($r['article_examples']), 'opportunities' => count($r['opportunities']), 'decisions' => array_count_values(array_column($r['opportunities'], 'decision')), 'finalHosts' => count($selectedHosts), 'finalBriefs' => count($r['briefs']), 'directAffiliateAllowed' => 0, 'merchantPermissionPending' => count($r['merchant_checks']), 'activeReferralOnlyExperiments' => 0, 'highRiskRejected' => collect($r['opportunities'])->filter(fn ($o) => in_array($o['site_reputation_risk'], ['HIGH', 'REJECT'], true) && $o['decision'] === 'REJECT')->count(), 'observedAuthorityPatternsRejected' => collect($r['opportunities'])->filter(fn ($o) => $o['authority_rental']['arrangement_observed'] && $o['authority_rental']['depends_on_host_ranking'] && $o['decision'] === 'REJECT')->count()]];
    }

    public function validateP25(mixed $input, array $baseline): array
    {
        $r = $this->contracts->parse('p25Schema', $input);
        foreach (['hosts' => 'host_id', 'host_inventory' => 'host_id', 'opportunities' => 'opportunity_id', 'merchant_checks' => 'check_id', 'serp_audits' => 'serp_id', 'sources' => 'evidence_id', 'briefs' => 'opportunity_id'] as $field => $key) {
            $this->unique(array_column($r[$field], $key));
        }
        $this->unique(array_column($r['hosts'], 'surface_id'));
        $this->unique($r['selected_opportunity_ids']);
        $this->unique($r['unchanged_opportunity_ids']);
        $hosts = array_column($r['hosts'], null, 'host_id');
        $opportunities = array_column($r['opportunities'], null, 'opportunity_id');
        $this->check($this->sameIds(array_column($r['host_inventory'], 'host_id'), array_column($baseline['hosts'], 'host_id')), 'P2 host inventory mismatch');
        $this->check(collect($r['host_inventory'])->filter(fn ($h) => $h['classification'] === 'SHORTLIST')->every(fn ($h) => isset($hosts[$h['host_id']])) && collect($r['hosts'])->every(fn ($h) => collect($r['host_inventory'])->contains(fn ($x) => $x['host_id'] === $h['host_id'] && $x['classification'] === 'SHORTLIST')), 'Shortlist mismatch');
        foreach ($r['hosts'] as $h) {
            $this->check($h['status'] !== 'SURFACE_UNKNOWN' || $h['gates_referral_only']['D'] !== 'PASS' && $h['gates_direct_affiliate']['D'] !== 'PASS', 'Unknown surface cannot pass workflow');
            $this->check($h['gates_direct_affiliate']['B'] !== 'NOT_REQUIRED_FOR_REFERRAL_ONLY', 'Referral-only exemption cannot authorize direct affiliate use');
            $this->check(($this->last($h['history'])['new_status'] ?? null) === $h['status'], 'Surface history mismatch');
        }
        $this->check($this->sameIds([...array_column($r['opportunities'], 'opportunity_id'), ...$r['unchanged_opportunity_ids']], array_column($baseline['opportunities'], 'opportunity_id')), 'Opportunity preservation mismatch');
        foreach ($r['opportunities'] as $o) {
            $h = $hosts[$o['host_id']] ?? null;
            $this->check($h !== null && $h['surface_id'] === $o['surface_id'], 'Unknown opportunity surface');
            $old = collect($baseline['opportunities'])->firstWhere('opportunity_id', $o['opportunity_id']);
            $this->check(($old['decision'] ?? null) === $o['history'][0]['old_status'] && ($this->last($o['history'])['new_status'] ?? null) === $o['decision'], 'Opportunity history mismatch');
            $this->check($o['qualification']['required_host_gates_pass'] === $this->policy->referralGatesPass($h, $o), 'Required host gates mismatch');
            $this->check($h['gates_referral_only']['B'] !== 'NOT_REQUIRED_FOR_REFERRAL_ONLY' || ! $o['direct_affiliate_proposed'] && ! $o['direct_affiliate_allowed'], 'Direct proposal cannot use referral-only exemption');
            $this->check($this->policy->evaluateP25($o, $h) === $o['decision'], 'Decision mismatch');
            $samples = array_values(array_filter($r['serp_audits'], fn ($s) => $s['opportunity_id'] === $o['opportunity_id']));
            $this->check(count($samples) === 3 && count(array_unique(array_column($samples, 'query_level'))) === 3, 'Head/mid/long evidence required');
            $this->check($o['qualification']['US_locale_verified'] === collect($samples)->every(fn ($s) => $s['market_verified']), 'USA locale mismatch');
            $this->check($o['qualification']['meaningful_SERP_gap'] === collect($samples)->contains(fn ($s) => $s['meaningful_gap_confirmed'] && $s['market_verified'] && $s['gap_confidence'] !== 'UNKNOWN'), 'Gap mismatch');
            $this->check(! $o['referral_only_viable'] || $o['Petsmartinn_target']['published'] && $o['Petsmartinn_target']['public_resolution'] === 'VERIFIED', 'Private target cannot be a viable active referral path');
        }
        $this->check(collect($r['serp_audits'])->every(fn ($s) => isset($opportunities[$s['opportunity_id']])), 'Unbound SERP sample');
        $this->check($this->sameIds(array_column($r['merchant_checks'], 'check_id'), array_column($baseline['merchant_checks'], 'check_id')), 'Only three existing merchant checks allowed');
        foreach ($r['merchant_checks'] as $c) {
            $old = collect($baseline['merchant_checks'])->firstWhere('check_id', $c['check_id']);
            $this->check($old !== null && $c['opportunity_id'] === $old['opportunity_id'] && $c['host_id'] === $old['host_id'], 'Merchant relationship changed');
            $this->check($c['history'][0]['old_status'] === $old['status'] && ($this->last($c['history'])['new_status'] ?? null) === $c['status'], 'Merchant history mismatch');
            $this->check(! in_array('VERIFY_REQUIRED', [$c['status']], true) && $c['confidence'] !== 'UNKNOWN' || ! $c['resolved'], 'Unknown merchant permission cannot be resolved');
        }
        foreach ($r['selected_opportunity_ids'] as $id) {
            $this->check(($opportunities[$id]['decision'] ?? null) === 'QUALIFIED_FOR_BRIEF' && collect($r['briefs'])->contains(fn ($b) => $b['opportunity_id'] === $id), 'Only qualified ideas with briefs may be selected');
        }
        $selectedHosts = array_values(array_unique(array_map(fn ($id) => $opportunities[$id]['host_id'], $r['selected_opportunity_ids'])));
        $this->check(count($selectedHosts) <= 2, 'Pilot exceeds two hosts');
        foreach ($r['briefs'] as $b) {
            $this->check(in_array($b['opportunity_id'], $r['selected_opportunity_ids'], true), 'HOLD/REWORK cannot receive briefs');
            $this->check(! array_diff($this->contracts->reference()['briefFieldsP25'], array_keys($b)), 'Incomplete brief');
            $this->check(! array_key_exists('body', $b) && ! array_key_exists('article_body', $b), 'Article prose prohibited');
            $this->check($b['direct_affiliate_allowed'] === false && $b['referral_only'] === true, 'Direct affiliate placement not authorized');
        }
        $decisions = array_fill_keys(['QUALIFIED_FOR_BRIEF', 'HOLD', 'REWORK', 'REJECT'], 0);
        foreach ($r['opportunities'] as $o) {
            $decisions[$o['decision']]++;
        }

        return ['registry' => $r, 'counts' => ['hostsShortlisted' => count($r['hosts']), 'hostsBackup' => collect($r['host_inventory'])->where('classification', 'BACKUP')->count(), 'hostsDropped' => collect($r['host_inventory'])->where('classification', 'DROP')->count(), 'exactSurfacesVerified' => collect($r['hosts'])->where('status', 'SURFACE_VERIFIED')->count(), 'conditionalSurfaces' => collect($r['hosts'])->where('status', 'SURFACE_CONDITIONAL')->count(), 'unknownSurfaces' => collect($r['hosts'])->where('status', 'SURFACE_UNKNOWN')->count(), 'ownerPropertyURLsVerified' => collect($r['hosts'])->filter(fn ($h) => $h['surface_url'] !== null)->count(), 'queriesChecked' => count($r['serp_audits']), 'USAConfirmedQueries' => collect($r['serp_audits'])->where('market_verified', true)->count(), 'meaningfulSERPGaps' => collect($r['opportunities'])->filter(fn ($o) => $o['qualification']['meaningful_SERP_gap'])->count(), 'merchantChecksResolved' => collect($r['merchant_checks'])->where('resolved', true)->count(), 'merchantChecksTotal' => 3, 'directAffiliatePermissionConfirmed' => 0, 'referralOnlyViable' => collect($r['opportunities'])->where('referral_only_viable', true)->count(), 'hostsPassingRequiredReferralGates' => collect($r['hosts'])->filter(fn ($h) => collect($r['opportunities'])->contains(fn ($o) => $o['host_id'] === $h['host_id'] && $this->policy->referralGatesPass($h, $o)))->count(), 'hostsPassingAllDirectGates' => collect($r['hosts'])->filter(fn ($h) => collect($h['gates_direct_affiliate'])->every(fn ($g) => $g === 'PASS'))->count(), 'focusedDecisions' => $decisions, 'unchangedIdeas' => count($r['unchanged_opportunity_ids']), 'finalHosts' => count($selectedHosts), 'finalBriefs' => count($r['briefs']), ...$r['actions']]];
    }
}
