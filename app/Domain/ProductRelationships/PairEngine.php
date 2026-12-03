<?php

namespace App\Domain\ProductRelationships;

use App\Domain\Editorial\SourceContract;
use App\Domain\Evidence\FoundationPolicy;
use App\Domain\Evidence\TruthPolicy;
use App\Domain\Suitability\DecisionEngine;

class PairEngine
{
    private const FEATURES = ['front_attachment_available', 'reflective_trim', 'light_attachment_loop', 'handle'];

    public function __construct(private RelationshipPolicy $policy, private DecisionEngine $engine, private TruthPolicy $truth, private FoundationPolicy $foundation) {}

    public function factUsable(mixed $raw, string $at): bool
    {
        if (! $raw) {
            return false;
        }$f = (array) $raw;
        $now = $this->truth->timestamp($at);

        return $now !== null && $f['value'] !== null && ! (is_float($f['value']) && ! is_finite($f['value'])) && in_array($f['value_state'], ['KNOWN', 'VERIFIED_FALSE'], true) && (($f['value'] === false) === ($f['value_state'] === 'VERIFIED_FALSE')) && ! $f['conflict'] && $f['source_id'] !== null && $f['source_id'] !== '' && $f['source_priority'] !== null && $f['source_priority'] <= 2 && ($f['confidence'] ?? 0) >= .8 && ! in_array($f['source_status'], ['STALE', 'BLOCKED'], true) && in_array($this->foundation->freshness($f['verified_at'], $f['field'], $f['valid_until'], $now), ['CURRENT', 'AGING'], true) && $this->truth->fresh($f['source_verified_at'], 365 * 86400000, $now);
    }

    public function qualifyPair(array $a, array $b, array $c): array
    {
        if ($this->truth->timestamp($c['as_of']) === null) {
            throw new \InvalidArgumentException('Explicit valid calculation time required');
        }
        if ($a['product_id'] === $b['product_id']) {
            throw new \InvalidArgumentException('Distinct exact products required');
        }
        if (collect([$a, $b])->contains(fn ($p) => $p['is_demo'] || $p['source'] === 'AMAZON_MOCK')) {
            throw new \InvalidArgumentException('Demo/mock products excluded before buyer-substitution or relationship analysis');
        }
        $ref = $this->policy->reference();
        $required = $ref['harnessRequired'];
        $decisive = $ref['decisiveFields'];
        $get = fn ($p, $key) => collect($p['facts'])->firstWhere('field', $key);
        $value = fn ($p, $key) => $this->factUsable($get($p, $key), $c['as_of']) ? $get($p, $key)['value'] : null;
        $identity = collect([$a, $b])->every(fn ($p) => collect(['exact_product_name', 'model', 'species', 'product_type'])->every(fn ($key) => $value($p, $key) !== null));
        $active = collect([$a, $b])->every(fn ($p) => ! in_array($p['status'], ['DISCONTINUED', 'REPLACED', 'UNKNOWN'], true));
        $job = function ($p) use ($value) {
            $explicit = $value($p, 'core_job');
            if (is_string($explicit)) {
                return $explicit;
            }

            return $value($p, 'product_type') === 'DOG_HARNESS' && $value($p, 'species') === 'DOG' && is_string($value($p, 'manufacturer_positioning')) && preg_match('/walking|chest attachment for redirecting pulling dogs/i', $value($p, 'manufacturer_positioning')) ? 'DOG_WALKING_EQUIPMENT' : null;
        };
        $ja = $job($a);
        $jb = $job($b);
        $same = $ja !== null && $jb !== null ? $ja === $jb : null;
        $family = $value($a, 'product_type') === 'DOG_HARNESS' && $value($b, 'product_type') === 'DOG_HARNESS';
        $columns = $this->engine->comparisonInputs($a, $b, $c['as_of']);
        $shared = array_values(array_filter($columns, fn ($f) => $f['a']['label'] === 'VERIFIED' && $f['b']['label'] === 'VERIFIED'));
        $sharedFields = array_column($shared, 'field');
        $coverage = $family ? 100 * count(array_intersect($required, $sharedFields)) / count($required) : null;
        $differences = array_values(array_filter($columns, fn ($f) => in_array($f['field'], $decisive, true) && $f['a']['label'] === 'VERIFIED' && $f['b']['label'] === 'VERIFIED' && json_encode($f['a']['value']) !== json_encode($f['b']['value'])));
        $allDecisive = $family && ! array_diff($decisive, $sharedFields);
        $missing = $family ? array_values(array_diff($required, $sharedFields)) : ['SUPPORTED_FAMILY_REQUIREMENTS'];
        $conflicting = collect([$a, $b])->contains(fn ($p) => collect($p['facts'])->contains(fn ($f) => in_array($f['field'], [...$required, ...$decisive, 'exact_product_name', 'model', 'species'], true) && $f['conflict']));
        $featureKnown = array_values(array_filter($columns, fn ($f) => in_array($f['field'], self::FEATURES, true) && $f['a']['label'] === 'VERIFIED' && $f['b']['label'] === 'VERIFIED' && is_bool($f['a']['value']) && is_bool($f['b']['value'])));
        $substitution = $same === false ? 'NONE' : ($same && $identity && ($c['archived_comparison_framing'] || $c['internal_path_verified']) ? 'MEDIUM' : null);
        $priceA = $value($a, 'price');
        $priceB = $value($b, 'price');
        $currencyA = $get($a, 'price')['unit'] ?? null;
        $currencyB = $get($b, 'price')['unit'] ?? null;
        $price = (is_int($priceA) || is_float($priceA)) && $priceA > 0 && (is_int($priceB) || is_float($priceB)) && $priceB > 0 && $currencyA && $currencyA === $currencyB ? 100 * min($priceA, $priceB) / max($priceA, $priceB) : null;
        $scorecard = ['same_job_score' => $same === null ? null : ($same ? 100 : 0), 'buyer_substitution_score' => $substitution === 'MEDIUM' ? 75 : ($substitution === 'NONE' ? 0 : null), 'feature_overlap_score' => $featureKnown ? 100 * collect($featureKnown)->filter(fn ($f) => $f['a']['value'] === $f['b']['value'])->count() / count($featureKnown) : null, 'meaningful_difference_score' => $differences ? 100 : ($allDecisive ? 0 : null), 'shared_attribute_coverage' => $coverage, 'query_evidence_score' => count($c['query_evidence_urls']) ? 75 : null, 'decision_path_score' => $c['internal_path_verified'] ? 100 : null, 'price_proximity_score_or_null' => $price, 'evidence_confidence' => $identity && $same && ! $conflicting && $coverage == 100 && $coverage !== null ? 'MEDIUM' : 'LOW', 'weighted_pair_utility' => null];
        app(SourceContract::class)->parse((object) $scorecard, $ref['schemas']['scorecard']);
        $weighted = array_filter($ref['method']['weights'], fn ($w) => $w > 0);
        if (collect(array_keys($weighted))->every(fn ($key) => is_int($scorecard[$key]) || is_float($scorecard[$key]))) {
            $scorecard['weighted_pair_utility'] = 0;
            foreach ($weighted as $key => $weight) {
                $scorecard['weighted_pair_utility'] += $scorecard[$key] * $weight / 100;
            }
        }
        $decision = 'INSUFFICIENT_DATA';
        $reasons = [];
        if ($same === false) {
            $decision = 'NOT_COMPARABLE';
            $reasons[] = 'Different explicitly verified core user jobs';
        } elseif ($c['nonexclusive_feature_pair']) {
            $decision = 'SUPPRESS';
            $reasons[] = 'Feature concepts may coexist; preserve teaching context instead of an exclusive exact-product comparison';
        } elseif (! $identity || ! $active) {
            $reasons[] = 'Exact current identity/status incomplete';
        } elseif ($conflicting) {
            $reasons[] = 'Decision-critical conflict requires manual review';
        } elseif ($same && $allDecisive && ! $differences) {
            $decision = 'SUPPRESS';
            $reasons[] = 'Complete declared decisive set has no meaningful difference; color/variant/retailer variation cannot justify a page';
        } elseif ($same && $differences && $coverage == 100 && $coverage !== null && $substitution === 'MEDIUM' && ($c['archived_comparison_framing'] || $c['internal_path_verified']) && $c['independent_pair_module'] && ! $c['medical_review_required']) {
            $decision = 'QUALIFIED';
            $reasons[] = 'Verified shared walking job, plausible substitution, current shared required attributes, sourced nontrivial differences and a retained buyer decision path';
        } elseif ($same && ($c['archived_comparison_framing'] || $c['internal_path_verified'])) {
            $decision = 'CONDITIONAL';
            $reasons[] = 'Plausible buyer choice; missing evidence/modules or professional review prevents full pair qualification';
        } else {
            $reasons[] = 'No verified common job and supported decisive field set';
        }
        $result = ['product_a' => $a['product_id'], 'product_b' => $b['product_id'], 'decision' => $decision, 'reasons' => $reasons, 'shared_job' => $same ? $ja : null, 'buyer_substitution' => $substitution, 'scorecard' => $scorecard, 'price_proximity' => $price === null ? 'UNKNOWN' : 'VERIFIED_CURRENT_OPTIONAL', 'shared_attribute_fields' => $sharedFields, 'shared_required_fields' => array_values(array_intersect($required, $sharedFields)), 'missing_evidence' => $missing, 'meaningful_differences' => $differences, 'feature_evidence' => ['declared' => self::FEATURES, 'shared_known' => array_column($featureKnown, 'field'), 'unknown' => array_values(array_diff(self::FEATURES, array_column($featureKnown, 'field')))], 'columns' => $columns, 'manual_review_required' => true, 'review_triggers' => ['PAIR_METHOD_AND_EDITORIAL_REVIEW_PENDING', ...(! $active ? ['PRODUCT_STATUS_UNCLEAR'] : []), ...($missing ? ['IMPORTANT_FIELDS_MISSING'] : []), ...($conflicting ? ['CRITICAL_FIELD_CONFLICT'] : []), ...($c['medical_review_required'] ? ['PROFESSIONAL_REVIEW_REQUIRED'] : [])], 'confidence' => $scorecard['evidence_confidence'], 'method_version' => $ref['method']['version'], 'as_of' => $c['as_of'], 'input_hash' => $this->engine->fingerprint(['a' => $a, 'b' => $b, 'c' => $c]), 'public_usable' => false];

        return [...$result, 'result_hash' => $this->engine->fingerprint($result)];
    }
}
