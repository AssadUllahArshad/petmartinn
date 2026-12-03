<?php

namespace App\Domain\PageBriefs;

use App\Domain\Editorial\SourceContract;
use App\Domain\Evidence\TruthPolicy;
use App\Domain\PagePlanning\PlanningPolicy;
use App\Domain\ProductRelationships\PairEngine;
use App\Domain\Suitability\DecisionEngine;

class BriefEngine
{
    public function __construct(private PairEngine $pairs, private DecisionEngine $engine, private PlanningPolicy $planning) {}

    public function reference(): array
    {
        static $ref;

        return $ref ??= json_decode(file_get_contents(database_path('schema/page-briefs-reference.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    private function hash(mixed $value): string
    {
        return $this->engine->fingerprint($value);
    }

    private function fact(array $product, string $key): ?array
    {
        return collect($product['facts'])->firstWhere('field', $key);
    }

    private function unique(array $values): array
    {
        return array_values(array_unique($values));
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public function usableFact(?array $fact, array $input): bool
    {
        if (! ($fact['observation_id'] ?? null) || ! $this->pairs->factUsable($fact, $input['generated_at'])) {
            return false;
        }
        $source = collect($input['source_records'])->firstWhere('id', $fact['source_id']);

        return $source !== null && $source['priority'] === (TruthPolicy::PRIORITY[$source['sourceType']] ?? null) && $source['priority'] === $fact['source_priority'] && $source['verified_at'] === $fact['source_verified_at'] && ! in_array($source['status'], ['STALE', 'BLOCKED'], true);
    }

    private function factClaim(array $product, array $fact): array
    {
        $claim = ['claim_id' => 'claim-'.substr($this->hash([$product['product_id'], $fact['field'], $fact['value'], $fact['observation_id']]), 0, 20), 'claim' => ($product['variant'] ?? $product['product_id']).': '.$fact['field'].' = '.$this->text($fact['value']).($fact['unit'] ? ' '.$fact['unit'] : ''), 'claim_type' => $fact['field'] === 'manufacturer_positioning' ? 'ATTRIBUTED_MANUFACTURER_STATEMENT' : 'FACT', 'product_id' => $product['product_id'], 'source_ids' => [$fact['source_id']], 'supporting_fields' => [$fact['field']], 'observation_ids' => [$fact['observation_id']], 'verified_at' => $fact['verified_at'], 'rule' => 'EXACT_STORED_FIELD'];
        if ($fact['field'] === 'manufacturer_positioning') {
            $claim['claim'] = 'Manufacturer-stated use context: '.$this->text($fact['value']);
        }

        return $claim;
    }

    private function rangeClaim(array $product, array $input): ?array
    {
        $min = $this->fact($product, 'girth_min');
        $max = $this->fact($product, 'girth_max');
        if (! $this->usableFact($min, $input) || ! $this->usableFact($max, $input) || ! is_numeric($min['value']) || is_string($min['value']) || ! is_numeric($max['value']) || is_string($max['value']) || $min['value'] <= 0 || $min['value'] >= $max['value'] || ! $min['unit'] || $min['unit'] !== $max['unit']) {
            return null;
        }
        $dates = [$min['verified_at'], $max['verified_at']];
        sort($dates);

        return ['claim_id' => 'claim-'.substr($this->hash([$product['product_id'], 'interval', $min, $max]), 0, 20), 'claim' => 'Verified stored variant girth interval: '.$this->text($min['value']).'–'.$this->text($max['value']).' '.$min['unit'].'; not a complete fit assessment', 'claim_type' => 'DERIVED', 'product_id' => $product['product_id'], 'source_ids' => $this->unique([$min['source_id'], $max['source_id']]), 'supporting_fields' => ['girth_min', 'girth_max'], 'observation_ids' => [$min['observation_id'], $max['observation_id']], 'verified_at' => end($dates), 'rule' => 'NUMERIC_GIRTH_INTERVAL'];
    }

    public function verifyClaims(array $brief, array $input): bool
    {
        $fields = [...$this->reference()['specFields'], ...array_merge(...array_values($this->reference()['guideFields']))];
        foreach ($brief['claims_allowed'] as $claim) {
            $p = collect($input['verified_records'])->firstWhere('product_id', $claim['product_id']);
            if (! $p || $p['is_demo'] || $p['source'] === 'AMAZON_MOCK') {
                return false;
            }
            $facts = array_map(fn ($k) => $this->fact($p, $k), $claim['supporting_fields']);
            if (collect($facts)->contains(fn ($f) => ! $this->usableFact($f, $input) || ! ($f['observation_id'] ?? null))) {
                return false;
            }
            if ($claim['rule'] === 'EXACT_STORED_FIELD') {
                if (count($facts) !== 1 || ! in_array($facts[0]['field'], $fields, true) || $this->hash($claim) !== $this->hash($this->factClaim($p, $facts[0]))) {
                    return false;
                }
            } else {
                $range = $this->rangeClaim($p, $input);
                if ($range === null || $this->hash($claim) !== $this->hash($range)) {
                    return false;
                }
            }
        }

        return true;
    }

    public function auditBriefFacts(array $brief, array $input): bool
    {
        if (! $this->verifyClaims($brief, $input)) {
            return false;
        }
        foreach ($brief['table_rows'] as $row) {
            foreach ($row['cells'] as $cell) {
                $p = collect($input['verified_records'])->firstWhere('product_id', $cell['product_id']);
                $f = $p ? $this->fact($p, $row['field']) : null;
                if ($cell['status'] === 'VERIFIED') {
                    if (! $this->usableFact($f, $input) || $this->hash($cell['value']) !== $this->hash($f['value']) || $this->hash($cell['source_ids']) !== $this->hash([$f['source_id']]) || $cell['verified_at'] !== $f['verified_at'] || $cell['unit'] !== $f['unit']) {
                        return false;
                    }
                } elseif ($cell['value'] !== null || count($cell['source_ids']) || $cell['verified_at'] !== null || $cell['unit'] !== null) {
                    return false;
                }
            }
        }
        $ids = array_column($brief['claims_allowed'], 'claim_id');
        foreach ([...$brief['who_it_is_for'], ...$brief['who_should_avoid'], ...$brief['faq'], ['claim_ids' => $brief['quick_answer_claim_ids']]] as $row) {
            if (array_diff($row['claim_ids'], $ids)) {
                return false;
            }
        }

        return true;
    }

    private function title(array $input): string
    {
        $identity = function ($id) use ($input) {
            $p = collect($input['verified_records'])->firstWhere('product_id', $id);
            $model = $p ? $this->fact($p, 'model') : null;
            $brand = $p ? $this->fact($p, 'brand') : null;

            return $this->usableFact($model, $input) && $this->usableFact($brand, $input) ? ['model' => (string) $model['value'], 'brand' => (string) $brand['value']] : null;
        };
        $a = $identity($input['candidate']['entity_a']);
        $b = $identity($input['candidate']['entity_b']);
        $title = match ($input['candidate']['page_type']) {
            'PRODUCT_REVIEW' => $a ? $a['brand'].' '.$a['model'].' Harness Review' : 'Product Review — Identity Verification Required',
            'COMPARISON' => $a && $b ? $a['brand'].' '.$a['model'].' vs '.($a['brand'] === $b['brand'] ? '' : $b['brand'].' ').$b['model'].' Harnesses' : 'Comparison — Identity Verification Required',
            'BEST_FOR' => 'Small-Dog Harness Selection — Blocked Research Plan',
            default => mb_strtoupper(mb_substr($input['query'], 0, 1)).mb_substr($input['query'], 1),
        };

        return preg_match('/safest|most durable|best ever|best overall|escape.proof|vet recommended/i', $title) ? 'Research Plan — Unsupported Title Claim Blocked' : $title;
    }

    public function generateBrief(array $input): array
    {
        foreach (['query', 'intent', 'page_candidate_id', 'template_family', 'verified_records', 'source_records', 'relationship_records', 'use_case_records', 'existing_page_context', 'internal_graph_context'] as $key) {
            if (! array_key_exists($key, $input)) {
                throw new \InvalidArgumentException('Complete structured input required: '.$key);
            }
        }
        $this->planning->candidate($input['candidate']);
        $c = $input['candidate'];
        if ($input['page_candidate_id'] !== $c['page_id'] || $input['query'] !== $c['primary_query'] || $input['intent'] !== $c['intent'] || $input['template_family'] !== $c['template_family'] || $input['existing_page_context']['candidate_snapshot_hash'] !== $this->hash($c)) {
            throw new \InvalidArgumentException('Candidate/context identity mismatch');
        }
        if (app(TruthPolicy::class)->timestamp($input['generated_at']) === null) {
            throw new \InvalidArgumentException('Actual valid generation time required');
        }
        if (collect($input['verified_records'])->contains(fn ($p) => $p['is_demo'] || $p['source'] === 'AMAZON_MOCK')) {
            throw new \InvalidArgumentException('No demo/mock records in briefs');
        }
        $eligibility = $this->planning->pageEligibility($c);
        if (! $eligibility['eligible_for_brief'] && ! $input['diagnostic']) {
            throw new \InvalidArgumentException('Candidate not eligible: explicit private diagnostic mode required');
        }
        $ref = $this->reference();
        if (! isset($ref['templates'][$c['page_type']])) {
            throw new \InvalidArgumentException('Unsupported brief family');
        }
        $fields = in_array($c['page_type'], ['PRODUCT_REVIEW', 'COMPARISON'], true) ? $ref['specFields'] : ($c['page_type'] === 'GUIDE' ? ($ref['guideFields'][$input['query']] ?? []) : []);
        $records = $c['page_type'] === 'PRODUCT_REVIEW' ? array_values(array_filter($input['verified_records'], fn ($p) => $p['product_id'] === $c['entity_a'])) : ($c['page_type'] === 'BEST_FOR' ? [] : $input['verified_records']);
        if ($c['page_type'] === 'PRODUCT_REVIEW' && count($records) !== 1 || $c['page_type'] === 'COMPARISON' && (count($records) !== 2 || ! in_array($c['entity_a'], array_column($records, 'product_id'), true) || ! in_array($c['entity_b'], array_column($records, 'product_id'), true))) {
            throw new \InvalidArgumentException('Exact page-specific canonical entities required');
        }
        $claimFacts = $allowed = $unknowns = [];
        foreach ($records as $p) {
            foreach ($fields as $key) {
                $f = $this->fact($p, $key);
                if ($this->usableFact($f, $input)) {
                    $claimFacts[] = ['p' => $p, 'f' => $f];
                    $allowed[] = $this->factClaim($p, $f);
                } else {
                    $conflict = $f['conflict'] ?? false;
                    $hasValue = ($f['value'] ?? null) !== null;
                    $unknowns[] = ['product_id' => $p['product_id'], 'field' => $key, 'value' => null, 'status' => $conflict ? 'CONFLICT' : ($hasValue ? 'STALE_OR_UNVERIFIED' : 'UNKNOWN'), 'reason' => $conflict ? 'Unresolved source conflict' : ($hasValue ? 'Current source/date/confidence policy not satisfied' : 'No verified source-backed value'), 'decision_critical' => in_array($key, $c['required_data'], true)];
                }
            }
        }
        if (in_array('girth_min', $fields, true) && in_array('girth_max', $fields, true)) {
            foreach ($records as $p) {
                $range = $this->rangeClaim($p, $input);
                if ($range !== null) {
                    $allowed[] = $range;
                }
            }
        }
        foreach ($c['missing_critical_fields'] as $key) {
            if (! in_array($key, array_column($unknowns, 'field'), true)) {
                $unknowns[] = ['product_id' => null, 'field' => $key, 'value' => null, 'status' => 'UNKNOWN', 'reason' => 'Existing manifest critical requirement remains unresolved', 'decision_critical' => true];
            }
        }
        $rows = [];
        foreach ($records ? $fields : [] as $field) {
            $cells = array_map(function ($p) use ($field, $input) {
                $f = $this->fact($p, $field);
                $ok = $this->usableFact($f, $input);

                return ['product_id' => $p['product_id'], 'value' => $ok ? $f['value'] : null, 'status' => $ok ? 'VERIFIED' : 'NOT VERIFIED', 'source_ids' => $ok ? [$f['source_id']] : [], 'verified_at' => $ok ? $f['verified_at'] : null, 'unit' => $ok ? $f['unit'] : null];
            }, $records);
            $all = collect($cells)->every(fn ($cell) => $cell['status'] === 'VERIFIED');
            $rows[] = ['field' => $field, 'cells' => $cells, 'product_a_value' => $cells[0]['value'] ?? null, 'product_b_value' => $cells[1]['value'] ?? null, 'difference' => count($cells) === 1 ? 'SINGLE_PRODUCT' : ($all ? ($this->hash($cells[0]['value']) === $this->hash($cells[1]['value']) ? 'VERIFIED_EQUAL' : 'VERIFIED_DIFFERENCE') : 'NOT VERIFIED'), 'decision_relevance' => in_array($field, ['leash_attachment_points', 'between_sizes_instruction'], true) ? 'Configuration or model-specific sizing instruction; not proof of performance or fit' : ($field === 'manufacturer_positioning' ? 'Attributed manufacturer context; not independent effectiveness evidence' : 'Scoped exact-variant source fact; no inferred superiority'), 'verification_status' => $all ? 'VERIFIED' : (collect($cells)->contains(fn ($cell) => $cell['status'] === 'VERIFIED') ? 'PARTIAL' : 'NOT VERIFIED')];
        }
        $differences = [];
        if ($c['page_type'] === 'COMPARISON') {
            foreach ($rows as $r) {
                if ($r['difference'] === 'VERIFIED_DIFFERENCE' && in_array($r['field'], ['leash_attachment_points', 'between_sizes_instruction'], true)) {
                    $differences[] = ['attribute' => $r['field'], 'product_a_value' => $r['product_a_value'], 'product_b_value' => $r['product_b_value'], 'why_difference_matters' => $r['decision_relevance'], 'source_ids' => $this->unique(collect($r['cells'])->flatMap(fn ($cell) => $cell['source_ids'])->all()), 'verified_at' => array_values(array_filter(array_column($r['cells'], 'verified_at')))];
                }
            }
        }
        $forWho = $faq = [];
        foreach ($records as $p) {
            $claim = collect($allowed)->first(fn ($a) => $a['product_id'] === $p['product_id'] && $a['supporting_fields'][0] === 'front_attachment_available');
            $f = $this->fact($p, 'front_attachment_available');
            if ($claim && ($f['value'] ?? null) === true) {
                $forWho[] = ['description' => 'Users seeking a documented front attachment on this exact variant', 'claim_ids' => [$claim['claim_id']], 'limitation' => 'Attribute-level interest only; individual fit and pulling-control performance remain unverified'];
            }
            if ($claim && $c['page_type'] === 'PRODUCT_REVIEW') {
                $faq[] = ['question' => 'Is a front attachment documented for this exact variant?', 'answer' => 'Manufacturer record: '.$this->text($f['value']).'. This does not establish pulling-control effectiveness.', 'claim_ids' => [$claim['claim_id']], 'status' => 'SOURCE_BACKED_ANSWER'];
            }
        }
        $avoids = array_map(fn ($a) => ['description' => 'This exact stored variant does not cover girth measurements outside its verified interval. Individual fit within the interval remains unverified.', 'claim_ids' => [$a['claim_id']], 'status' => 'DERIVED_VARIANT_LIMIT'], array_values(array_filter($allowed, fn ($a) => $a['rule'] === 'NUMERIC_GIRTH_INTERVAL')));
        if (! $avoids) {
            $avoids[] = ['description' => 'UNKNOWN: no source-reviewed reader exclusion or individual fit verdict supplied', 'claim_ids' => [], 'status' => 'UNKNOWN'];
        }
        $alternatives = [];
        if ($c['page_type'] === 'PRODUCT_REVIEW') {
            foreach ($input['relationship_records'] as $r) {
                if ($r['product_a'] === $c['entity_a'] && $r['relationship_type'] === 'ALTERNATIVE' && ! in_array($r['status'], ['REJECTED', 'DEPRECATED'], true)) {
                    $alternatives[] = ['relationship_id' => $r['relationship_id'], 'product_id' => $r['product_b'], 'status' => $r['status'] === 'VERIFIED' ? 'VERIFIED' : ($r['status'] === 'HOLD_DATA' ? 'HOLD_DATA' : 'PROPOSED_WITH_WARNING'), 'reason' => $r['reason'], 'warning' => 'Private Step 7 relationship only: '.implode('; ', $r['missing_evidence']), 'public_usable' => false];
                }
            }
        }
        $graph = $input['internal_graph_context'];
        $linkIds = $this->unique([$c['parent_page_id'], ...array_column(array_filter($graph['edges'], fn ($e) => $e['from_page_id'] === $c['page_id'] && $e['status'] === 'PLANNED'), 'to_page_id')]);
        $links = [];
        foreach (array_slice($linkIds, 0, 6) as $id) {
            $p = collect($graph['pages'])->firstWhere('page_id', $id);
            $hub = collect($graph['hubs'])->firstWhere('page_id', $id);
            $edge = collect($graph['edges'])->first(fn ($e) => $e['from_page_id'] === $c['page_id'] && $e['to_page_id'] === $id);
            if (! $p && ! $hub) {
                throw new \InvalidArgumentException('Unknown planned link target');
            }
            $anchor = $hub ? $hub['name'] : match (true) {
                $p['page_type'] === 'PRODUCT_REVIEW' => str_replace(' dog harness with handle review', ' harness review', $p['primary_query']),
                $p['page_type'] === 'COMPARISON' => 'compare Front Range with Web Master',
                $p['primary_query'] === 'how to measure a dog for a harness' => 'our dog harness sizing guide',
                default => $p['primary_query'] ?? $id,
            };
            $links[] = ['target_page_id' => $id, 'target_status' => $p['status'] ?? 'EXISTING_DEVELOPMENT_HUB_NOINDEX', 'relationship' => $edge['relationship_type'] ?? 'PARENT_CONTEXT', 'suggested_anchor' => $anchor, 'reason' => $edge['reason'] ?? 'Contextual parent identified by existing manifest; no public link emitted', 'renderability' => 'PLANNED_PRIVATE_ONLY'];
        }
        $sourceNotes = [];
        foreach ($input['source_records'] as $s) {
            $claims = array_values(array_filter($allowed, fn ($a) => in_array($s['id'], $a['source_ids'], true)));
            if ($claims) {
                $sourceNotes[] = ['source_id' => $s['id'], 'source' => $s['title'], 'url' => $s['url'], 'supporting_fields' => $this->unique(collect($claims)->flatMap(fn ($a) => $a['supporting_fields'])->all()), 'source_priority' => $s['priority'], 'verified_at' => $s['verified_at'], 'limitations' => $s['limitations']];
            }
        }
        $unknownFields = array_column($unknowns, 'field');
        $warnings = ['DIAGNOSTIC ONLY: candidate '.$c['status'].'; not content approval', 'Do not claim hands-on testing or a ranked winner', 'Do not infer breed fit, comfort, safety or performance from design attributes'];
        if (in_array('price', $unknownFields, true)) {
            $warnings[] = 'Do not publish a current price without fresh verification';
        }
        if (array_intersect(['rating', 'review_count'], $unknownFields)) {
            $warnings[] = 'Do not state Amazon/customer ratings or review counts from missing data';
        }
        if (in_array('handle', $unknownFields, true)) {
            $warnings[] = 'Front Range handle is NOT VERIFIED; do not claim it has no handle';
        }
        foreach ($input['existing_page_context']['operational_gaps'] as $g) {
            if ($g['image_rights_unresolved']) {
                $warnings[] = 'IMAGE RIGHTS UNRESOLVED: '.$g['product_id'];
            }
            if ($g['affiliate_missing']) {
                $warnings[] = 'AFFILIATE LINK NEEDED: '.$g['product_id'];
            }
        }
        if ($c['page_type'] === 'GUIDE') {
            $warnings[] = 'Stored model-specific attributes do not constitute complete guide instructions';
        }
        if ($c['page_type'] === 'BEST_FOR') {
            $warnings[] = 'No qualified small-fit products or approved small-fit method; no selection criteria or ranking generated';
        }
        $warnings = $this->unique($warnings);
        $knownFields = $this->unique(collect($allowed)->flatMap(fn ($a) => $a['supporting_fields'])->all());
        $unique = array_map(function ($m) use ($knownFields) {
            $verified = array_values(array_intersect($knownFields, $m['input_fields']));

            return ['module_id' => $m['module_id'], 'purpose' => $m['purpose'], 'input_fields' => $m['input_fields'], 'verified_inputs' => $verified, 'missing_inputs' => array_values(array_diff($m['input_fields'], $verified)), 'status' => $verified ? 'AVAILABLE_DIAGNOSTIC' : 'UNAVAILABLE'];
        }, $c['unique_modules']);
        if ($c['page_type'] === 'COMPARISON' && $differences) {
            $unique[0]['verified_inputs'][] = 'meaningful_differences_verified';
            $unique[0]['status'] = 'AVAILABLE_DIAGNOSTIC';
            $unique[0]['missing_inputs'] = array_values(array_diff($unique[0]['missing_inputs'], $unique[0]['verified_inputs']));
        }
        $blocked = array_map(fn ($p) => ['claim' => $p[0], 'reason_blocked' => 'No current reviewed evidence for this exact claim; source design facts do not establish the asserted outcome', 'missing_evidence' => [$p[1]], 'required_review_type' => $p[2]], $ref['blockedPolicy']);
        $quickFields = ['exact_product_name', 'front_attachment_available', 'leash_attachment_points', 'between_sizes_instruction', ...($input['query'] === 'how to clean a dog harness' ? ['care'] : []), ...($input['query'] === 'how to measure a dog for a harness' ? ['girth_min', 'girth_max'] : [])];
        $quickClaims = array_values(array_filter($allowed, fn ($a) => in_array($a['supporting_fields'][0], $quickFields, true)));
        $quick = $c['page_type'] === 'BEST_FOR' ? 'UNKNOWN: no approved small-fit method or qualified product set.' : ($quickClaims ? 'Verified diagnostic inputs: '.implode('; ', array_column($quickClaims, 'claim')).'. Individual fit, performance and a final recommendation remain UNKNOWN. '.($c['page_type'] === 'GUIDE' ? 'Complete source-reviewed teaching instructions remain unavailable.' : 'No overall winner is established.') : 'UNKNOWN: complete source-reviewed instructions or identity are not available.');
        $modulePlan = array_map(function ($module) use ($allowed, $differences, $faq, $alternatives, $graph, $c) {
            $hasData = in_array($module, ['Verified Product Snapshot', 'Shared Verified Attributes', 'Sources', 'Factual Warnings', 'Warnings'], true) && count($allowed) > 0 || $module === 'Key Differences' && count($differences) > 0 || $module === 'FAQ' && count($faq) > 0 || $module === 'Alternatives' && count($alternatives) > 0 || $module === 'Comparison Opportunity' && collect($graph['edges'])->contains(fn ($e) => $e['from_page_id'] === $c['page_id'] && $e['relationship_type'] === 'NEXT_DECISION');

            return ['module' => $module, 'status' => $hasData ? 'AVAILABLE_DIAGNOSTIC' : (! $allowed ? 'UNAVAILABLE' : 'BLOCKED'), 'claim_ids' => $hasData ? array_column($allowed, 'claim_id') : [], 'reason' => $hasData ? 'Scoped evidence only; final prose and publication not generated' : 'No approved page-specific evidence/interpretation for this module; do not fill with generic prose'];
        }, $ref['templates'][$c['page_type']]);
        $dates = array_column($allowed, 'verified_at');
        sort($dates);
        $hasUnique = collect($unique)->contains(fn ($m) => $m['status'] === 'AVAILABLE_DIAGNOSTIC');
        $brief = ['page_id' => $c['page_id'], 'brief_status' => 'BRIEF_BLOCKED', 'page_type' => $c['page_type'], 'query' => $input['query'], 'intent' => $input['intent'], 'title' => $this->title($input), 'h1' => $this->title($input), 'quick_answer' => $quick, 'quick_answer_claim_ids' => array_column($quickClaims, 'claim_id'), 'selection_criteria' => [], 'table_rows' => $rows, 'key_differences' => $differences, 'who_it_is_for' => $forWho, 'who_should_avoid' => $avoids, 'alternatives' => $alternatives, 'faq' => $faq, 'internal_links' => $links, 'source_notes' => $sourceNotes, 'factual_warnings' => $warnings, 'unknown_fields' => $unknowns, 'claims_allowed' => $allowed, 'claims_blocked' => $blocked, 'evidence_summary' => ['verified_fields' => count($claimFacts), 'unknown_fields' => count($unknowns), 'conflicts' => collect($unknowns)->where('status', 'CONFLICT')->count(), 'last_verified' => $dates ? end($dates) : null, 'decision_critical_fields_missing' => $c['missing_critical_fields']], 'schema_version' => $ref['schemaVersion'], 'generator_version' => $ref['generatorVersion'], 'generated_at' => $input['generated_at'], 'method_version' => 'manifest-v1 / buyer-pair-1.0.0 / brief-policy-1.0.0', 'template_family' => $input['template_family'], 'diagnostic' => $input['diagnostic'], 'best_for_readiness' => $c['best_for'], 'selection_criteria_status' => $c['page_type'] === 'BEST_FOR' ? 'HOLD_DATA' : 'NOT_APPLICABLE', 'unique_value_modules' => $unique, 'module_plan' => $modulePlan, 'next_evidence_needed' => [...$c['missing_critical_fields'], ...$c['source_requirements'], ...($c['image_requirement'] === 'IMAGE_REQUIRED' ? array_values(array_filter($warnings, fn ($w) => str_starts_with($w, 'IMAGE RIGHTS'))) : [])], 'qa_gates' => [], 'boilerplate_forecast' => ['risk' => $hasUnique ? 'MEDIUM' : 'HIGH', 'compared_with' => [], 'duplicate_modules' => [], 'required_data_specific_modules' => array_column($unique, 'module_id'), 'basis' => 'Forecast only: unavailable unique inputs imply HIGH risk; structural/module reuse requires evidence-specific differentiation, not cosmetic wording'], 'handoff' => ['content_generation_allowed' => false, 'editorial_review_required' => true, 'image_required' => $c['image_requirement'] === 'IMAGE_REQUIRED', 'affiliate_link_required_for_cta' => in_array($c['page_type'], ['PRODUCT_REVIEW', 'COMPARISON', 'BEST_FOR'], true), 'medical_review_required' => $c['medical_review_required']], 'audit' => ['input_record_ids' => $this->unique([$c['page_id'], ...array_values(array_filter([$input['existing_page_context']['manifest_id'], $input['existing_page_context']['content_id']], fn ($id) => $id !== null && $id !== '')), ...array_column($records, 'product_id'), ...array_map(fn ($pair) => $pair['f']['observation_id'], $claimFacts), ...array_column($input['relationship_records'], 'relationship_id'), ...array_column($input['use_case_records'], 'id')]), 'source_ids' => array_column($sourceNotes, 'source_id'), 'method_versions' => [$c['method_version'], ...array_map(fn ($m) => $m['id'].'@'.$m['version'], $input['use_case_records'])], 'input_hash' => $this->hash($input), 'candidate_status' => $c['status'], 'warnings' => $warnings, 'manual_overrides' => []]];
        $qa = ['candidate_status_pass' => $eligibility['eligible_for_brief'] ? 'PASS' : 'HOLD', 'intent_pass' => $c['quality_gate_state']['intent_valid'] === true ? 'PASS' : 'HOLD', 'data_pass' => $eligibility['data_readiness'] === 'DATA_READY' && ($c['page_type'] !== 'COMPARISON' || ($input['existing_page_context']['comparison_qualification']['decision'] ?? null) === 'QUALIFIED') ? 'PASS' : 'HOLD', 'source_pass' => $c['quality_gate_state']['source_coverage_pass'] === true ? 'PASS' : 'HOLD', 'claim_provenance_pass' => $this->auditBriefFacts($brief, $input) ? 'PASS' : 'FAIL', 'unknown_handling_pass' => collect($rows)->every(fn ($r) => collect($r['cells'])->every(fn ($cell) => $cell['status'] === 'VERIFIED' || $cell['value'] === null)) ? 'PASS' : 'FAIL', 'unique_value_pass' => $hasUnique ? 'PASS' : 'HOLD', 'duplicate_risk_pass' => $c['quality_gate_state']['duplicate_pass'] === true ? 'PASS' : 'HOLD', 'internal_graph_pass' => $links ? 'PASS' : 'HOLD'];
        $brief['qa_gates'] = $qa;
        $ready = collect($qa)->every(fn ($v) => $v === 'PASS') && ! collect($unknowns)->contains(fn ($u) => $u['decision_critical']) && $brief['evidence_summary']['conflicts'] === 0;
        $brief['brief_status'] = $ready ? ($unknowns ? 'BRIEF_PARTIAL' : 'BRIEF_READY') : 'BRIEF_BLOCKED';
        $brief['handoff']['content_generation_allowed'] = $brief['brief_status'] === 'BRIEF_READY' && ! $input['diagnostic'];
        $this->validate($brief);

        return $brief;
    }

    private function validate(array $brief): void
    {
        app(SourceContract::class)->parse(json_decode(json_encode($brief, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR), $this->reference()['schema']);
    }

    public function forecastBoilerplate(array $briefs): array
    {
        return array_map(function ($b) use ($briefs) {
            $siblings = array_values(array_filter($briefs, fn ($s) => $s['page_id'] !== $b['page_id'] && $s['page_type'] === $b['page_type']));
            $b['boilerplate_forecast']['compared_with'] = array_column($siblings, 'page_id');
            $b['boilerplate_forecast']['duplicate_modules'] = array_values(array_filter(array_column($b['module_plan'], 'module'), fn ($m) => collect($siblings)->contains(fn ($s) => in_array($m, array_column($s['module_plan'], 'module'), true))));
            if (! collect($b['unique_value_modules'])->contains(fn ($m) => $m['status'] === 'AVAILABLE_DIAGNOSTIC')) {
                $b['boilerplate_forecast']['risk'] = 'HIGH';
            }
            $this->validate($b);

            return $b;
        }, $briefs);
    }
}
