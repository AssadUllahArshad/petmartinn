<?php

namespace App\Domain\PagePlanning;

use App\Domain\Editorial\SourceContract;

class PlanningPolicy
{
    public function reference(): array
    {
        static $reference;

        return $reference ??= json_decode(file_get_contents(database_path('schema/page-planning-reference.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function pageEligibility(mixed $p): array
    {
        $g = (array) data_get($p, 'quality_gate_state');
        $bf = data_get($p, 'best_for');
        $data = $g['data_sufficient'] === true && count(data_get($p, 'missing_critical_fields')) === 0 && (! $bf || (data_get($bf, 'currently_verified_products') >= data_get($bf, 'currently_eligible_products') && data_get($bf, 'currently_eligible_products') >= data_get($bf, 'minimum_verified_products') && data_get($bf, 'field_coverage') == 1 && data_get($bf, 'field_coverage') !== null && data_get($bf, 'meaningful_differentiation_pass') === true && data_get($bf, 'conflict_pass') === true && data_get($bf, 'use_case_method_status') === 'APPROVED_READY' && data_get($bf, 'eligibility_method_status') === 'APPROVED_READY' && data_get($bf, 'comparison_data_status') === 'VERIFIED'));
        $ready = $data && collect(['intent_valid', 'entity_distinct', 'serp_supported', 'unique_value_possible', 'duplicate_pass', 'source_coverage_pass', 'freshness_pass', 'editorial_review_pass'])->every(fn ($key) => $g[$key] === true) && ! $g['medical_review_required'] && (! $g['image_required'] || $g['image_rights_pass'] === true) && (data_get($p, 'page_type') !== 'COMPARISON' || $g['comparison_qualified'] === true);
        $decision = data_get($p, 'reconciliation.decision');
        $status = match (true) {
            $g['medical_review_required'] => 'HOLD_REVIEW',$decision === 'MERGE' => 'MERGE',$decision === 'CANONICAL_ONLY' => 'CANONICAL_ONLY',$decision === 'NOINDEX_UTILITY' => 'NOINDEX_UTILITY',! $data => 'HOLD_DATA',$g['duplicate_pass'] !== true => 'HOLD_DUPLICATE',$g['source_coverage_pass'] !== true || $g['freshness_pass'] !== true => 'HOLD_SOURCE',$g['image_required'] && $g['image_rights_pass'] !== true => 'HOLD_IMAGE',default => $ready ? 'READY_FOR_BRIEF' : 'HOLD_REVIEW'
        };

        return ['status' => $status, 'data_readiness' => $data ? 'DATA_READY' : 'HOLD_DATA', 'eligible_for_brief' => $ready && $status === 'READY_FOR_BRIEF'];
    }

    public function candidate(mixed $input): array
    {
        $object = json_decode(json_encode($input, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        app(SourceContract::class)->parse($object, $this->reference()['schemas']['candidate']);
        $p = (array) $object;
        if ($p['canonical_owner'] !== $p['page_id'] || $p['canonical_intent_owner'] !== $p['page_id']) {
            $this->fail('One reconciled candidate owns the intent');
        }
        if ($p['page_type'] === 'BEST_FOR' && ! $p['best_for']) {
            $this->fail('BEST_FOR requires per-case minimums and trigger');
        }
        if ($p['page_type'] !== 'BEST_FOR' && $p['best_for']) {
            $this->fail('BEST_FOR policy belongs to a best-for candidate');
        }
        if ($p['page_type'] === 'GUIDE' && ! $p['guide_plan']) {
            $this->fail('Guide must declare its teaching job');
        }
        if (in_array($p['page_type'], ['PRODUCT_REVIEW', 'COMPARISON'], true) && ! $p['entity_a']) {
            $this->fail('Exact entity required');
        }
        if ($p['page_type'] === 'COMPARISON' && (! $p['entity_b'] || $p['entity_a'] === $p['entity_b'])) {
            $this->fail('Comparison requires two distinct exact entities');
        }
        if (($p['image_requirement'] === 'IMAGE_REQUIRED') !== $p['quality_gate_state']->image_required) {
            $this->fail('Image gate must match declared requirement');
        }
        if ($p['medical_review_required'] !== $p['quality_gate_state']->medical_review_required) {
            $this->fail('Medical gate mismatch');
        }
        $derived = $this->pageEligibility($p);
        if ($p['status'] !== $derived['status'] || $p['data_readiness'] !== $derived['data_readiness'] || $p['quality_gate_state']->eligible_for_brief !== $derived['eligible_for_brief']) {
            $this->fail('Stored status/readiness must match deterministic gates');
        }

        return $p;
    }

    public function validateGraph(array $pages, array $edges, array $externalIds): array
    {
        $pages = array_map(fn ($p) => (array) $p, $pages);
        $edges = array_map(fn ($e) => (array) $e, $edges);
        $ids = array_column($pages, 'page_id');
        $all = array_unique([...$ids, ...$externalIds]);
        if (count(array_unique($ids)) !== count($pages)) {
            $this->fail('Duplicate candidate ID');
        }
        foreach (['provisional_slug', 'intent_group_id', 'primary_query'] as $field) {
            if (count(array_unique(array_column($pages, $field))) !== count($pages)) {
                $this->fail('Duplicate ownership: '.$field);
            }
        }
        $seen = [];
        foreach ($edges as $edge) {
            app(SourceContract::class)->parse(json_decode(json_encode((object) $edge)), $this->reference()['schemas']['edge']);
            if (! in_array($edge['from_page_id'], $all, true) || ! in_array($edge['to_page_id'], $all, true) || $edge['from_page_id'] === $edge['to_page_id']) {
                $this->fail('Dangling/self edge');
            }if ($edge['status'] === 'LIVE') {
                $this->fail('Planning cannot declare live links to candidates');
            }$key = $edge['from_page_id'].'|'.$edge['to_page_id'].'|'.$edge['relationship_type'];
            if (isset($seen[$key])) {
                $this->fail('Duplicate edge');
            }$seen[$key] = true;
        }
        foreach ($pages as $page) {
            $this->candidate($page);
            if (! in_array($page['parent_page_id'], $all, true)) {
                $this->fail('Missing parent');
            }if ($page['index_recommendation'] === 'CONDITIONAL_FUTURE_INDEX' && ! collect($edges)->contains(fn ($e) => $e['to_page_id'] === $page['page_id'] && in_array($e['status'], ['PLANNED', 'AVAILABLE_PRIVATE'], true))) {
                $this->fail('Orphan future candidate');
            }
            foreach ([...$page['internal_link_parents'], ...$page['internal_link_children'], ...$page['sibling_candidates'], ...$page['comparison_candidates'], ...data_get($page, 'guide_plan.supports', [])] as $id) {
                if (! in_array($id, $all, true)) {
                    $this->fail('Unknown relationship target');
                }
            }
            if (! in_array($page['parent_page_id'], $page['internal_link_parents'], true)) {
                $this->fail('Parent metadata mismatch');
            }
            foreach ($page['internal_link_parents'] as $id) {
                if (! collect($edges)->contains(fn ($e) => $e['from_page_id'] === $id && $e['to_page_id'] === $page['page_id'])) {
                    $this->fail('Missing inbound declared edge');
                }
            }
            foreach ($page['internal_link_children'] as $id) {
                if (! collect($edges)->contains(fn ($e) => $e['from_page_id'] === $page['page_id'] && $e['to_page_id'] === $id)) {
                    $this->fail('Missing outbound declared edge');
                }
            }
        }
        foreach ($pages as $page) {
            $visited = [$page['page_id']];
            $id = $page['parent_page_id'];
            while (in_array($id, $ids, true)) {
                if (in_array($id, $visited, true)) {
                    $this->fail('Parent cycle');
                }$visited[] = $id;
                $id = collect($pages)->firstWhere('page_id', $id)['parent_page_id'];
            }
        }

        return ['candidates' => count($pages), 'edges' => count($edges), 'orphans' => 0];
    }

    public function csvManifest(array $pages): string
    {
        $fields = array_keys((array) ($pages[0] ?? []));
        $safe = function ($value) {
            $text = $value === null ? '' : (is_array($value) || is_object($value) ? json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value));
            if (preg_match('/^[-=+@]/', $text)) {
                $text = "'".$text;
            }

            return '"'.str_replace('"', '""', $text).'"';
        };

        return implode(',', array_map($safe, $fields))."\n".implode("\n", array_map(fn ($p) => implode(',', array_map(fn ($field) => $safe(data_get($p, $field)), $fields)), $pages))."\n";
    }

    private function fail(string $message): never
    {
        throw new \InvalidArgumentException($message);
    }
}
