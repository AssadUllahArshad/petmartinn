<?php

namespace App\Domain\ExternalDistribution;

class DistributionPolicy
{
    public function evaluateRisk(array $risk): array
    {
        $flags = array_keys(array_filter($risk['red_flags'], fn ($v) => $v === true));
        if ($risk['primary_value'] === 'AUTHORITY_RENTAL') {
            return ['rating' => 'REJECT', 'site_reputation_risk' => 'HIGH', 'redFlags' => $flags, 'reasons' => ['Primary value is authority rental; hard rejection']];
        }
        if (count($flags) >= 2) {
            return ['rating' => 'REJECT', 'site_reputation_risk' => 'HIGH', 'redFlags' => $flags, 'reasons' => ['Multiple reputation red flags; default reject, no automatic override']];
        }
        $unknown = array_keys(array_filter($risk['dimensions'], fn ($d) => $d['level'] === 'UNKNOWN'));
        $high = array_keys(array_filter($risk['dimensions'], fn ($d) => $d['level'] === 'HIGH'));
        $nullFlag = in_array(null, $risk['red_flags'], true);
        $rating = $high || $unknown || $nullFlag || $risk['primary_value'] === 'UNKNOWN' ? 'HIGH' : ($flags || collect($risk['dimensions'])->contains(fn ($d) => $d['level'] === 'MEDIUM') ? 'MEDIUM' : 'LOW');

        return ['rating' => $rating, 'site_reputation_risk' => $nullFlag ? 'UNASSESSED' : ($flags ? 'HIGH' : 'LOW'), 'redFlags' => $flags, 'reasons' => [...array_map(fn ($k) => 'High: '.$k, $high), ...array_map(fn ($k) => 'Unverified: '.$k, $unknown)]];
    }

    public function evaluateOpportunity(array $o, array $h): array
    {
        $hostRisk = $this->evaluateRisk($h['risk']);
        $opportunityRisk = $this->evaluateRisk($o['risk']);
        $severity = ['LOW', 'MEDIUM', 'HIGH', 'REJECT'];
        $risk = array_search($hostRisk['rating'], $severity, true) >= array_search($opportunityRisk['rating'], $severity, true) ? $hostRisk : $opportunityRisk;
        if ($h['business_model'] === 'AUTHORITY_RENTAL') {
            return ['status' => 'REJECTED', 'risk' => [...$risk, 'rating' => 'REJECT', 'site_reputation_risk' => 'HIGH'], 'reasons' => ['Host business model is authority rental']];
        }
        if ($risk['rating'] === 'REJECT') {
            return ['status' => 'REJECTED', 'risk' => $risk, 'reasons' => $risk['reasons']];
        }
        $reasons = [];
        if ($o['requires_medical_treatment'] || $o['paraphrase_only'] || $o['independent_value_without_link'] === false || in_array($o['relationship'], ['FULL_DUPLICATE', 'PARAPHRASED_DUPLICATE', 'TOKEN_SWAP'], true)) {
            $reasons[] = 'Treatment topic, derivative-only copy, or no independent reader value';
        }
        if (preg_match('/^(dog products|amazon pet products|best pet stuff)$/iD', trim($o['topic']))) {
            $reasons[] = 'Vague topic has no audience-specific decision problem';
        }
        if (collect(['reader', 'buying_task', 'constraint', 'outcome'])->contains(fn ($k) => mb_strlen(trim($o[$k])) < 12)) {
            $reasons[] = 'Define reader, task, constraint and outcome concretely';
        }
        if ($h['policy_status'] === 'NOT_ALLOWED' || $h['operational_status'] === 'REJECTED') {
            $reasons[] = 'Host policy or operational rejection';
        }
        if ($reasons) {
            return ['status' => 'REJECTED', 'risk' => $risk, 'reasons' => $reasons];
        }
        if ($hostRisk['rating'] === 'HIGH') {
            $reasons[] = 'Host-level control/policy risk unresolved';
        }
        if ($h['operational_status'] !== 'ACTIVE') {
            $reasons[] = 'Host is not active and approved';
        }
        if ($h['policy_status'] !== 'VERIFIED_CURRENT' || ! $h['policy_scope_complete']) {
            $reasons[] = 'Complete current host policy review required';
        }
        if ($o['serp_validation_status'] !== 'VERIFIED') {
            $reasons[] = 'External market-specific intent evidence pending';
        }
        if (! $o['overlap_review']['approved']) {
            $reasons[] = 'Five-axis overlap and independent value review pending';
        }
        if ($o['independent_value_without_link'] !== true) {
            $reasons[] = 'Independent reader value not confirmed';
        }
        if (! $o['human_review_approved'] || ! $o['approved_author_id']) {
            $reasons[] = 'Real approved identity and human review pending';
        }
        if (array_intersect($o['unique_value'], ['REAL_FIRST_HAND_EXPERIENCE', 'PERSONAL_EXPERTISE']) && ! $o['first_hand_evidence_ids']) {
            $reasons[] = 'First-hand/expertise claim lacks genuine evidence';
        }
        if ($risk['rating'] === 'HIGH') {
            $reasons[] = 'Unresolved high/unknown risk inputs';
        }

        return ['status' => $reasons ? 'HOLD' : 'QUALIFIED', 'risk' => $risk, 'reasons' => $reasons];
    }

    public function affiliateGate(array $o, array $h): string
    {
        $d = $o['disclosure'];
        $allowed = $h['operational_status'] === 'ACTIVE' && $h['policy_status'] === 'VERIFIED_CURRENT' && $h['policy_scope_complete'] && in_array($h['affiliate_links_allowed'], ['ALLOWED', 'CONDITIONAL'], true) && $o['merchant_policy_status'] === 'VERIFIED_CURRENT' && count($o['merchant_policy_evidence_ids']) > 0 && $o['affiliate_link_allowed'] === true && (bool) $d['disclosure_text'] && (bool) $d['last_verified'] && $o['human_review_approved'] && (bool) $o['approved_author_id'] && (bool) $o['reviewed_at'] && $o['independent_value_without_link'] === true && $d['disclosure_required'] !== null && $d['platform_disclosure_required'] !== null && $d['merchant_disclosure_required'] !== null && (bool) $d['disclosure_position'];

        return $allowed ? 'PERMITTED_AFTER_REVIEW' : 'HOLD';
    }

    public function assertP1Transition(string $from, string $to): void
    {
        if (in_array($to, ['PUBLISHED_EXTERNALLY', 'REMOVED'], true)) {
            throw new \InvalidArgumentException('P1 does not record publication/removal actions; separate authorized human workflow required');
        }
        $allowed = ['DISCOVERED' => ['RESEARCH', 'HOLD', 'REJECTED'], 'RESEARCH' => ['HOLD', 'REJECTED'], 'HOLD' => ['RESEARCH', 'REJECTED']];
        if (! in_array($to, $allowed[$from] ?? [], true)) {
            throw new \InvalidArgumentException('P1 transition requires further scoped qualification/brief approval; no automatic promotion');
        }
    }

    public function projectEconomics(array $e): array
    {
        $costs = [$e['publishing_cost'], $e['research_cost'], $e['editorial_cost'], $e['software_cost']];
        $totalCost = in_array(null, $costs, true) ? null : array_sum($costs);
        $calculate = function ($s) use ($e) {
            $values = [$s['estimated_visits'], $s['outbound_ctr'], $s['merchant_conversion'], $s['basket_value'], $e['commission_rate'], $e['reversal_rate'], ...($e['link_path'] === 'OWNED_SITE' ? [$s['owned_site_merchant_ctr']] : [])];

            return in_array(null, $values, true) ? null : $s['estimated_visits'] * $s['outbound_ctr'] * ($e['link_path'] === 'OWNED_SITE' ? $s['owned_site_merchant_ctr'] : 1) * $s['merchant_conversion'] * $s['basket_value'] * $e['commission_rate'] * (1 - $e['reversal_rate']);
        };

        return ['label' => 'ILLUSTRATIVE', 'low' => $calculate($e['low']), 'base' => $calculate($e['base']), 'high' => $calculate($e['high']), 'totalCost' => $totalCost];
    }

    public function emergencyState(string $trigger): string
    {
        return in_array($trigger, ['POLICY_CHANGED', 'ACCOUNT_WARNING', 'REPEATED_REMOVAL', 'AFFILIATE_PROHIBITED', 'HOST_UNSUITABLE', 'SYSTEMIC_DUPLICATION', 'SPAM_COMPLAINT', 'ENFORCEMENT_VISIBILITY_COLLAPSE', 'AUTHORITY_RENTAL_DRIFT'], true) ? 'PAUSED' : 'REVIEW_REQUIRED';
    }

    public function evaluateP2Opportunity(array $o, array $h): string
    {
        $a = $o['authority_rental'];
        if ($a['depends_on_host_ranking'] || $a['selected_for_dr_da'] || $a['paid_subfolder_offer'] || $a['ranking_promise'] || ! $o['independent_value_without_link'] || ! $o['unique_value'] || $o['site_reputation_risk'] === 'REJECT' || $h['policy_status'] === 'NOT_SUITABLE') {
            return 'REJECT';
        }
        if ($o['relationship'] === 'TOO_DUPLICATIVE' || $o['excluded_clinical_angle'] || $o['site_reputation_risk'] === 'HIGH') {
            return 'REWORK';
        }

        return in_array($h['policy_status'], ['VERIFY_REQUIRED', 'RESTRICTED'], true) || in_array($h['gates']['A'], ['FAIL', 'UNKNOWN'], true) || $h['gates']['C'] !== 'PASS' || $h['gates']['D'] !== 'PASS' || collect($o['qualification'])->contains(fn ($v) => ! $v) ? 'HOLD' : 'QUALIFY';
    }

    public function referralGatesPass(array $h, array $o): bool
    {
        $g = $h['gates_referral_only'];

        return ! in_array($h['status'], ['SURFACE_UNKNOWN', 'SURFACE_NOT_ALLOWED'], true) && $g['A'] === 'PASS' && $g['C'] === 'PASS' && $g['D'] === 'PASS' && ($g['B'] === 'PASS' || $g['B'] === 'NOT_REQUIRED_FOR_REFERRAL_ONLY' && $o['referral_only'] && ! $o['direct_affiliate_proposed'] && ! $o['direct_affiliate_allowed']);
    }

    public function evaluateP25(array $o, array $h): string
    {
        if (! $o['would_publish_without_ranking_advantage'] || ! $h['would_publish_without_host_ranking_advantage'] || ! $o['independent_usefulness'] || $o['site_reputation_risk'] === 'REJECT' || $h['site_reputation_risk'] === 'REJECT' || $h['status'] === 'SURFACE_NOT_ALLOWED') {
            return 'REJECT';
        }
        if ($o['overlap_decision'] !== 'COMPLEMENTARY') {
            return 'REWORK';
        }

        return $o['site_reputation_risk'] === 'HIGH' || $h['site_reputation_risk'] === 'HIGH' || collect($o['qualification'])->contains(fn ($v) => ! $v) || ! $this->referralGatesPass($h, $o) || ! $o['referral_only_viable'] || ! $o['Petsmartinn_target']['record_exists'] || ! $o['Petsmartinn_target']['published'] || $o['Petsmartinn_target']['public_resolution'] !== 'VERIFIED' || collect(['critical_policy', 'source_facts', 'USA_gap'])->contains(fn ($k) => ! in_array($o['confidence'][$k] ?? null, ['HIGH', 'MEDIUM'], true)) ? 'HOLD' : 'QUALIFIED_FOR_BRIEF';
    }

    public function p27Readiness(array $gates, array $editorial): array
    {
        $blockers = array_values(array_filter(app(Contracts::class)->reference()['ownedDestinationGates'], fn ($g) => ($gates[$g] ?? null) !== true));
        $ready = ! $blockers;

        return ['referralReadyContent' => $ready, 'ownedDestinationGate' => $ready ? 'PASS' : 'FAIL', 'blockers' => $blockers, 'indexReady' => $ready && $editorial['intentValidated'] && $editorial['editorApproved'] && $editorial['authorAssigned'], 'readyToPublish' => $ready && $editorial['editorApproved'] && $editorial['authorAssigned']];
    }
}
