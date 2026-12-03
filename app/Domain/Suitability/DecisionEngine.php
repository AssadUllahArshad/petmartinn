<?php

namespace App\Domain\Suitability;

use App\Domain\Evidence\FoundationPolicy;
use App\Domain\Evidence\TruthPolicy;

class DecisionEngine
{
    public function __construct(private Contracts $contracts, private TruthPolicy $truth, private FoundationPolicy $foundation) {}

    public function fingerprint(mixed $value): string
    {
        return hash('sha256', $this->truth->canonical($this->jsonCompatible($value)));
    }

    private function jsonCompatible(mixed $value): mixed
    {
        if (is_float($value) && ! is_finite($value)) {
            return null;
        }
        if (is_array($value)) {
            return array_map($this->jsonCompatible(...), $value);
        }
        if ($value instanceof \stdClass) {
            $result = new \stdClass;
            foreach ((array) $value as $key => $item) {
                $result->{$key} = $this->jsonCompatible($item);
            }

            return $result;
        }

        return $value;
    }

    public function convertLength(float $value, string $from, string $to): ?float
    {
        $factors = ['in' => 25.4, 'cm' => 10, 'mm' => 1];

        return is_finite($value) && isset($factors[$from],$factors[$to]) ? $value * $factors[$from] / $factors[$to] : null;
    }

    private function usable(?array $fact, array $requirement, int $now): bool
    {
        if (! $fact || is_float($fact['value']) && ! is_finite($fact['value']) || ! in_array($this->foundation->state($fact['value']), ['KNOWN', 'VERIFIED_FALSE'], true) || (($fact['value'] === false) !== ($fact['value_state'] === 'VERIFIED_FALSE')) || $fact['value'] === null || ! in_array($fact['value_state'], ['KNOWN', 'VERIFIED_FALSE'], true)) {
            return false;
        }

        return ! $fact['conflict'] && (bool) $fact['source_id'] && $fact['source_priority'] !== null && $fact['source_priority'] <= $requirement['evidence_priority'] && $fact['confidence'] !== null && $fact['confidence'] >= $requirement['minimum_source_confidence'] && ! in_array($fact['source_status'], ['STALE', 'BLOCKED'], true) && in_array($this->foundation->freshness($fact['verified_at'], $fact['field'], $fact['valid_until'], $now), ['CURRENT', 'AGING'], true) && $this->truth->fresh($fact['source_verified_at'], 365 * 86400000, $now);
    }

    private function compare(mixed $value, array $r): ?bool
    {
        $numeric = fn ($v) => is_int($v) || is_float($v);
        $same = fn ($a, $b) => $this->truth->canonical($a) === $this->truth->canonical($b);

        return match ($r['comparison_operator']) {
            'EQ' => $same($value, $r['threshold']), 'NEQ' => ! $same($value, $r['threshold']),
            'GTE' => $numeric($value) && $numeric($r['threshold']) ? $value >= $r['threshold'] : null,
            'LTE' => $numeric($value) && $numeric($r['threshold']) ? $value <= $r['threshold'] : null,
            'IN' => collect($r['allowed_values'])->contains(fn ($v) => $same($v, $value)),
            'CONTAINS' => is_array($value) ? collect($value)->contains(fn ($v) => $same($v, $r['threshold'])) : null,
            'PRESENT' => true, default => null
        };
    }

    public function evaluate(mixed $raw, array $product, mixed $rawSubject, array $context): array
    {
        $method = $this->contracts->parse('method', $raw);
        $subject = $this->contracts->parse('subject', $rawSubject);
        $now = $this->truth->timestamp($context['as_of']);
        if ($now === null) {
            throw new \InvalidArgumentException('Explicit evaluation timestamp required');
        }
        $outcomes = [];
        foreach ($method['requirements'] as $r) {
            $keys = $r['comparison_operator'] === 'SUBJECT_IN_GIRTH_RANGE' ? [$r['product_spec_key'], 'girth_max'] : [$r['product_spec_key']];
            $fields = array_map(fn ($key) => collect($product['facts'])->firstWhere('field', $key), $keys);
            $valid = collect($fields)->every(fn ($f) => $this->usable($f, $r, $now));
            $pass = null;
            $reason = 'NOT VERIFIED: missing, conflicted, stale, low-confidence or out-of-priority evidence';
            $boundary = false;
            if ($valid) {
                if ($r['comparison_operator'] === 'SUBJECT_IN_GIRTH_RANGE') {
                    [$lo,$hi] = $fields;
                    if (! isset($subject['girth'],$subject['unit'])) {
                        $reason = 'A measured dog girth and explicit unit are required; breed/size labels are not measurements';
                    } elseif (! (is_int($lo['value']) || is_float($lo['value'])) || ! (is_int($hi['value']) || is_float($hi['value'])) || ! $lo['unit'] || ! $hi['unit']) {
                        $reason = 'Verified typed bounds and units required';
                    } else {
                        $high = $this->convertLength($hi['value'], $hi['unit'], $lo['unit']);
                        $girth = $this->convertLength($subject['girth'], $subject['unit'], $lo['unit']);
                        $margin = isset($subject['measurement_uncertainty']) ? $this->convertLength($subject['measurement_uncertainty'], $subject['unit'], $lo['unit']) : 0;
                        if ($high === null || $girth === null || $margin === null || $lo['value'] > $high) {
                            $reason = 'Unsupported or inconsistent range units';
                        } elseif ($margin > 0 && ($girth - $margin <= $lo['value'] && $girth + $margin >= $lo['value'] || $girth - $margin <= $high && $girth + $margin >= $high)) {
                            $reason = 'Measurement uncertainty intersects a range boundary; manual measurement review required';
                            $boundary = true;
                        } else {
                            $pass = $girth >= $lo['value'] && $girth <= $high;
                            $boundary = $girth == $lo['value'] || $girth == $high;
                            $reason = $pass ? 'Inside the verified stored-variant girth interval; not a complete fit/safety assessment' : 'Outside the verified stored-variant girth interval';
                        }
                    }
                } else {
                    $pass = $this->compare($fields[0]['value'], $r);
                    $reason = $pass === null ? 'Typed value/operator mismatch; no coercion' : ($r['requirement_type'] === 'EVIDENCE_REQUIREMENT' ? 'Documented field meets source-priority/freshness/confidence policy' : ($pass ? 'Explicit verified condition matched' : 'Explicit verified condition did not match'));
                }
            }
            $critical = $r['required_for_eligibility'] || in_array($r['requirement_type'], ['HARD_REQUIREMENT', 'EVIDENCE_REQUIREMENT'], true);
            $disqualifies = $pass !== null && ($r['requirement_type'] === 'EXCLUSION' ? $pass : $r['requirement_type'] === 'HARD_REQUIREMENT' && ! $pass);
            $effect = $disqualifies ? 'DISQUALIFIES' : ($pass === null && $critical ? 'MISSING_CRITICAL' : ($r['weight'] > 0 && $pass !== null ? ($pass ? 'INCREASES_SCORE' : 'DECREASES_SCORE') : ($pass !== null && $critical ? 'QUALIFIES' : 'NO_EFFECT')));
            $provenance = [];
            foreach ($keys as $i => $field) {
                $f = $fields[$i];
                $known = $this->usable($f, $r, $now);
                $provenance[] = ['product_id' => $product['product_id'], 'use_case_id' => $method['use_case_id'], 'requirement_id' => $r['requirement_id'], 'field' => $field, 'value' => $known ? $f['value'] : null, 'recorded_value' => $this->jsonCompatible($f['value'] ?? null), 'value_state' => $known ? $f['value_state'] : 'UNKNOWN', 'source_id' => $f['source_id'] ?? null, 'observation_id' => $f['observation_id'] ?? null, 'source_priority' => $f['source_priority'] ?? null, 'verified_at' => $f['verified_at'] ?? null, 'confidence' => $f['confidence'] ?? null, 'conflict' => $f['conflict'] ?? null, 'freshness' => $f ? $this->foundation->freshness($f['verified_at'], $field, $f['valid_until'], $now) : 'UNKNOWN', 'decision_effect' => $effect];
            }
            if ($r['comparison_operator'] === 'SUBJECT_IN_GIRTH_RANGE') {
                $provenance[] = ['product_id' => $product['product_id'], 'use_case_id' => $method['use_case_id'], 'requirement_id' => $r['requirement_id'], 'field' => 'subject.girth', 'value' => $subject['girth'] ?? null, 'recorded_value' => $subject['girth'] ?? null, 'value_state' => isset($subject['girth']) ? 'KNOWN' : 'UNKNOWN', 'source_id' => null, 'observation_id' => null, 'source_priority' => null, 'verified_at' => null, 'confidence' => null, 'conflict' => null, 'freshness' => 'UNKNOWN', 'decision_effect' => $pass === null ? 'MISSING_CRITICAL' : $effect];
            }
            $outcomes[] = ['requirement_id' => $r['requirement_id'], 'name' => $r['name'], 'field' => $r['product_spec_key'], 'type' => $r['requirement_type'], 'critical' => $critical, 'pass' => $pass, 'reason' => $reason, 'disqualifies' => $disqualifies, 'missing_behavior' => $r['missing_data_behavior'], 'weight' => $r['weight'], 'contribution' => $pass === null ? null : ($pass ? $r['weight'] : 0), 'source_valid' => $valid, 'boundary' => $boundary, 'provenance' => $provenance];
        }
        $rows = collect($outcomes);
        $critical = $rows->where('critical', true)->values();
        $missing = $rows->filter(fn ($o) => $o['pass'] === null)->values();
        $disqualified = $rows->where('disqualifies', true)->values();
        $excluded = $product['is_demo'] || $product['source'] === 'AMAZON_MOCK' || in_array($product['status'], ['DISCONTINUED', 'REPLACED'], true) || $context['use_case_risk'] === 'YMYL_REVIEW_REQUIRED';
        $unknownIdentity = $product['identity_status'] !== 'VERIFIED' || ! in_array($product['status'], ['DRAFT', 'VERIFIED', 'PUBLISHED'], true);
        $criticalMissing = $missing->contains(fn ($o) => $o['critical']);
        $secondaryMissing = $missing->contains(fn ($o) => ! $o['critical'] && $o['missing_behavior'] !== 'OPTIONAL_FIELD_IGNORED');
        $coverage = $critical->count() ? $critical->filter(fn ($o) => $o['pass'] !== null)->count() / $critical->count() : 0;
        $eligibility = $excluded ? 'NOT_APPLICABLE' : ($disqualified->isNotEmpty() ? 'INELIGIBLE' : ($unknownIdentity || $criticalMissing || $coverage < $method['minimum_evidence_threshold'] ? 'INSUFFICIENT_DATA' : ($secondaryMissing ? 'PARTIALLY_ELIGIBLE' : 'ELIGIBLE')));
        $numericInputs = $rows->filter(fn ($o) => $o['weight'] > 0);
        $numericReady = $method['scoring_enabled'] && $method['mode'] === 'RANKED_ELIGIBILITY' && $numericInputs->isNotEmpty() && $numericInputs->every(fn ($o) => $o['pass'] !== null);
        $gates = ['requirements_pass' => count($method['requirements']) > 0, 'data_pass' => ! $unknownIdentity && ! $criticalMissing && $coverage >= $method['minimum_evidence_threshold'] && (! $method['scoring_enabled'] || $numericReady), 'source_pass' => $critical->isNotEmpty() && $critical->every(fn ($o) => $o['source_valid']), 'conflict_pass' => $rows->every(fn ($o) => collect($o['provenance'])->every(fn ($p) => $p['conflict'] !== true)), 'method_pass' => $context['method_approved'] && $context['approval_evidence_id'] !== null && ($method['mode'] === 'RANKED_ELIGIBILITY' ? $method['status'] === 'READY_FOR_SCORING' : in_array($method['status'], ['DEFINED', 'READY_FOR_SCORING'], true)) && $this->truth->timestamp($method['effective_date']) <= $now, 'reproducibility_pass' => true];
        $criticalEvidence = $critical->flatMap(fn ($o) => $o['provenance'])->filter(fn ($p) => ! str_starts_with($p['field'], 'subject.'));
        $uncertain = $criticalEvidence->contains(fn ($p) => $p['confidence'] !== null && $p['confidence'] < .9 || $p['source_priority'] !== null && $p['source_priority'] > 4) || $rows->contains(fn ($o) => $o['weight'] >= 50 && collect($o['provenance'])->contains(fn ($p) => $p['confidence'] !== null && $p['confidence'] < .95 || $p['source_priority'] !== null && $p['source_priority'] > 2));
        $passed = ! in_array(false, $gates, true);
        $manual = $excluded ? false : ! $passed || $uncertain || $rows->contains(fn ($o) => $o['boundary'] || $o['pass'] === null && $o['missing_behavior'] === 'REQUIRE_MANUAL_REVIEW') || $eligibility === 'PARTIALLY_ELIGIBLE';
        $score = $eligibility === 'ELIGIBLE' && $passed && $numericReady && ! $manual ? $numericInputs->sum('contribution') : null;
        $confidence = $unknownIdentity || $criticalMissing || $coverage < 1 || $critical->contains(fn ($o) => ! $o['source_valid']) || $criticalEvidence->contains(fn ($p) => $p['source_priority'] !== null && $p['source_priority'] > 4) ? 'LOW' : ($rows->contains(fn ($o) => $o['type'] === 'SOFT_REQUIREMENT' && $o['pass'] === null) || isset($subject['girth']) || $criticalEvidence->contains(fn ($p) => $p['confidence'] !== null && $p['confidence'] < .9 || $p['source_priority'] !== null && $p['source_priority'] > 2) ? 'MEDIUM' : 'HIGH');
        $limitations = [...$method['limitations'], ...($product['variant'] ? ['Variant scope: '.$product['variant']] : []), ...$missing->map(fn ($o) => $o['field'].': NOT VERIFIED; unknown is not absence or failure')->all(), ...($rows->contains(fn ($o) => $o['boundary']) ? ['Range boundary/measurement uncertainty needs manual fit review'] : [])];
        $evidence = $rows->flatMap(fn ($o) => array_column($o['provenance'], 'observation_id'))->filter()->unique()->sort()->values()->all();
        $result = ['product_id' => $product['product_id'], 'use_case_id' => $method['use_case_id'], 'method_id' => $method['method_id'], 'method_version' => $method['version'], 'subject_context_hash' => $this->fingerprint((object) $subject), 'evaluation_scope' => $method['scope'], 'eligibility_status' => $eligibility, 'score' => $score, 'score_max' => $score === null ? null : 100, 'score_percentage' => $score, 'score_status' => $score !== null ? 'READY' : ($passed && $method['mode'] === 'BINARY_ELIGIBILITY_ONLY' && ! $manual && $eligibility === 'ELIGIBLE' ? 'ELIGIBILITY_ONLY' : 'HOLD'), 'score_name' => $method['score_name'], 'reasons' => $outcomes, 'missing_fields' => $missing->map(fn ($o) => ['field' => $o['field'], 'requirement_id' => $o['requirement_id'], 'critical' => $o['critical'], 'behavior' => $o['missing_behavior'], 'reason' => $o['reason']])->all(), 'disqualifiers' => $disqualified->map(fn ($o) => ['requirement_id' => $o['requirement_id'], 'field' => $o['field'], 'reason' => $o['reason']])->all(), 'field_provenance' => $rows->flatMap(fn ($o) => $o['provenance'])->all(), 'evidence' => $evidence, 'evidence_completeness' => ['critical_coverage' => $coverage, 'meaning' => 'Confidence/eligibility gate, never a suitability bonus'], 'quality_gates' => $gates, 'confidence' => $confidence, 'manual_review_required' => $manual, 'situations_where_not_best' => $limitations, 'exclusion_reason' => $excluded ? 'Demo/mock, retired lifecycle or medical ranking is not applicable' : null];

        return [...$result, 'calculated_at' => $context['as_of'], 'result_hash' => $this->fingerprint($result)];
    }

    public function comparisonInputs(array $a, array $b, string $asOf): array
    {
        $now = $this->truth->timestamp($asOf);
        if ($now === null) {
            throw new \InvalidArgumentException('Explicit comparison timestamp required');
        }
        $keys = collect([...array_column($a['facts'], 'field'), ...array_column($b['facts'], 'field')])->unique()->sort()->values();
        $cell = function ($fact) use ($now) {
            return $this->usable($fact, ['evidence_priority' => 2, 'minimum_source_confidence' => .8], $now) ? ['value' => $fact['value'], 'label' => 'VERIFIED', 'source_id' => $fact['source_id'], 'verified_at' => $fact['verified_at']] : ['value' => null, 'label' => 'NOT VERIFIED', 'source_id' => $fact['source_id'] ?? null, 'verified_at' => $fact['verified_at'] ?? null];
        };

        return $keys->map(fn ($field) => ['field' => $field, 'a' => $cell(collect($a['facts'])->firstWhere('field', $field)), 'b' => $cell(collect($b['facts'])->firstWhere('field', $field))])->all();
    }

    private function sameContext(array $a, array $b): bool
    {
        return collect(['use_case_id', 'method_id', 'method_version', 'subject_context_hash', 'calculated_at'])->every(fn ($key) => $a[$key] === $b[$key]);
    }

    public function explainTopTwo(array $a, array $b): array
    {
        if ($a['score_status'] !== 'READY' || $b['score_status'] !== 'READY' || $a['score'] === null || $b['score'] === null || ! $this->sameContext($a, $b) || $a['score'] === $b['score']) {
            return ['status' => 'NO_JUSTIFIED_ORDER', 'ranking' => [], 'reason' => 'Two usable same-method numeric results with a meaningful difference are required; no arbitrary tie-break or best-overall award'];
        }
        [$first,$second] = $a['score'] > $b['score'] ? [$a, $b] : [$b, $a];
        $requirements = [];
        foreach ($first['reasons'] as $r) {
            $other = collect($second['reasons'])->firstWhere('requirement_id', $r['requirement_id']);
            if ($r['weight'] > 0 && $r['pass'] !== ($other['pass'] ?? null)) {
                $requirements[] = ['requirement' => $r['requirement_id'], 'why_it_matters' => $r['name'], 'product_a_evidence' => $r['provenance'], 'product_b_evidence' => $other['provenance'] ?? [], 'weighted_difference' => $r['contribution'] - $other['contribution']];
            }
        }

        return ['status' => 'SCENARIO_SPECIFIC_DIFFERENCE', 'ranking' => [$first['product_id'], $second['product_id']], 'decisive_requirements' => $requirements, 'situations_where_not_best' => $first['situations_where_not_best'], 'alternative_condition' => 'Re-evaluate measured context and verified constraints; choose the other eligible product only when those actual requirements change'];
    }

    public function bestForReadiness(array $policy, array $results, bool $differentiation): array
    {
        $rows = collect($results)->where('evaluation_scope', 'USE_CASE_SUITABILITY');
        $blockers = [];
        if ($policy['classification'] === 'YMYL_REVIEW_REQUIRED') {
            $blockers[] = 'PROFESSIONAL_REVIEW_REQUIRED';
        }
        if (in_array($policy['classification'], ['TOO_SUBJECTIVE', 'NOT_MATERIAL'], true)) {
            $blockers[] = 'REQUIREMENTS_NOT_DEFINED';
        }
        if ($policy['best_for_minimum_candidate_count'] === null || ! count($policy['best_for_required_fields'])) {
            $blockers[] = 'SCOPED_MINIMUMS_NOT_DEFINED';
        }
        if ($rows->map(fn ($r) => $r['method_id'].'@'.$r['method_version'].'|'.$r['subject_context_hash'].'|'.$r['calculated_at'])->unique()->count() > 1) {
            $blockers[] = 'MIXED_METHOD_OR_SUBJECT_SNAPSHOTS';
        }
        $qualified = $rows->filter(fn ($r) => $r['eligibility_status'] === 'ELIGIBLE' && ! $r['manual_review_required'] && ! in_array(false, $r['quality_gates'], true) && $r['evidence_completeness']['critical_coverage'] >= $policy['best_for_minimum_data_coverage'] && collect($policy['best_for_required_fields'])->every(fn ($key) => collect($r['field_provenance'])->contains(fn ($p) => $p['field'] === $key && $p['source_id'] && in_array($p['value_state'], ['KNOWN', 'VERIFIED_FALSE'], true))));
        $count = $qualified->pluck('product_id')->unique()->count();
        if ($policy['best_for_minimum_candidate_count'] !== null && $count < $policy['best_for_minimum_candidate_count']) {
            $blockers[] = 'INSUFFICIENT_DISTINCT_ELIGIBLE_PRODUCTS';
        }
        if (! $differentiation) {
            $blockers[] = 'MEANINGFUL_DIFFERENTIATION_NOT_VERIFIED';
        }

        return ['status' => in_array('PROFESSIONAL_REVIEW_REQUIRED', $blockers, true) ? 'HOLD_PROFESSIONAL_REVIEW' : (in_array('REQUIREMENTS_NOT_DEFINED', $blockers, true) ? 'HOLD_DEFINITION' : (count($blockers) ? 'HOLD_DATA' : 'DATA_READY')), 'qualified_distinct_products' => $count, 'required_candidate_count' => $policy['best_for_minimum_candidate_count'], 'blockers' => $blockers, 'public_page_ready' => false];
    }

    public function conditionalAlternative(array $a, array $b): array
    {
        if (! $this->sameContext($a, $b) || $a['eligibility_status'] !== 'INELIGIBLE' || $b['eligibility_status'] !== 'ELIGIBLE' || $a['manual_review_required'] || $b['manual_review_required'] || in_array(false, $a['quality_gates'], true) || in_array(false, $b['quality_gates'], true)) {
            return ['status' => 'NO_SUPPORTED_RELATIONSHIP', 'proposed_only' => true, 'publication_ready' => false];
        }

        return ['status' => 'REQUIRES_EDITORIAL_REVIEW', 'relationship_type' => 'ALTERNATIVE_WHEN_DOCUMENTED_CONSTRAINT_NOT_MET', 'from_product_id' => $a['product_id'], 'to_product_id' => $b['product_id'], 'use_case_id' => $a['use_case_id'], 'method_version' => $a['method_version'], 'reason' => $a['disqualifiers'], 'evidence' => $b['field_provenance'], 'proposed_only' => true, 'publication_ready' => false];
    }
}
