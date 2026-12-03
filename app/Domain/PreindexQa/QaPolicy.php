<?php

namespace App\Domain\PreindexQa;

class QaPolicy
{
    public function reference(): array
    {
        static $ref;

        return $ref ??= json_decode(file_get_contents(database_path('schema/preindex-qa-reference.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function evaluateQa(array $input): array
    {
        $categories = ['INTENT_GATE' => 'INTENT_EVIDENCE', 'DATA_GATE' => 'DATA_MISSING', 'UNIQUE_VALUE_GATE' => 'UNIQUE_VALUE_WEAK', 'DUPLICATION_GATE' => 'DUPLICATION_HIGH', 'TRUTH_GATE' => 'SOURCE_CONFLICT', 'SOURCE_GATE' => 'SOURCE_MISSING', 'INTERNAL_LINK_GATE' => 'LINK_GRAPH', 'INDEX_CONTROL_GATE' => 'CANONICAL_CONFLICT', 'SCHEMA_GATE' => 'TECHNICAL', 'UX_GATE' => 'UX', 'MOBILE_GATE' => 'UX', 'ACCESSIBILITY_GATE' => 'UX', 'FRESHNESS_GATE' => 'FRESHNESS', 'IMAGE_GATE' => 'IMAGE_RIGHTS', 'AFFILIATE_GATE' => 'AFFILIATE_LINK', 'DISCLOSURE_GATE' => 'DISCLOSURE_APPROVAL', 'EDITORIAL_GATE' => 'EDITORIAL_REVIEW', 'YMYL_REVIEW_GATE' => 'YMYL_REVIEW'];
        $gates = [];
        foreach ($this->reference()['gateNames'] as $name) {
            $v = $input['observations'][$name] ?? ['status' => 'HOLD', 'evidence' => [], 'reason' => 'No evaluated evidence; unknown is not a pass', 'required_fix' => 'Collect applicable evidence and rerun QA', 'owner' => 'EDITORIAL'];
            $applicable = match ($name) {
                'YMYL_REVIEW_GATE' => $input['professional_review_required'], 'IMAGE_GATE' => $input['image_required'] || $v['status'] !== 'NOT_APPLICABLE', 'AFFILIATE_GATE', 'DISCLOSURE_GATE' => $input['commercial_plan'], default => true
            };
            $critical = match ($name) {
                'IMAGE_GATE' => $input['image_required'], 'AFFILIATE_GATE', 'DISCLOSURE_GATE' => $input['monetized_launch_requested'], 'YMYL_REVIEW_GATE' => $input['professional_review_required'], default => true
            };
            $status = $applicable ? $v['status'] : 'NOT_APPLICABLE';
            $reason = $v['reason'];
            if ($applicable && ($status === 'NOT_APPLICABLE' || $status === 'PASS' && ! count($v['evidence']))) {
                $status = 'HOLD';
                $reason = 'Applicable gate lacks valid passing evidence: '.$reason;
            }
            if ($name === 'EDITORIAL_GATE' && $status === 'PASS' && ! $input['editorial_approval_verified']) {
                $status = 'HOLD';
                $reason = 'Actual editorial approval has not been verified';
            }
            $gates[] = ['gate' => $name, ...$v, 'status' => $status, 'reason' => $reason, 'applicable' => $applicable, 'criticality' => $critical ? 'CRITICAL' : 'NONCRITICAL'];
        }
        $blocked = array_values(array_filter($gates, fn ($g) => $g['applicable'] && $g['status'] !== 'PASS'));
        $critical = array_values(array_filter($blocked, fn ($g) => $g['criticality'] === 'CRITICAL'));
        $pass = ! $critical;
        $blockers = array_map(fn ($g) => ['blocker_id' => $input['candidate_id'].':'.$g['gate'], 'category' => $categories[$g['gate']], 'severity' => $g['criticality'] === 'CRITICAL' ? 'CRITICAL' : 'MAJOR', 'gate' => $g['gate'], 'status' => $g['status'], 'reason' => $g['reason'], 'evidence' => $g['evidence'], 'required_fix' => $g['required_fix'], 'owner' => $g['owner']], $blocked);
        $status = fn ($name) => collect($gates)->firstWhere('gate', $name)['status'];
        $publication = $pass && $input['editorial_approval_verified'] && $input['route_prepared'] && $input['index_controls_intentional'];
        $index = $publication && $input['index_approval_verified'];
        $monetization = $publication && $input['commercial_plan'] && $status('AFFILIATE_GATE') === 'PASS' && $status('DISCLOSURE_GATE') === 'PASS';
        $decision = match (true) {
            isset($input['explicit_decision']) => $input['explicit_decision'],
            $input['professional_review_required'] && $status('YMYL_REVIEW_GATE') !== 'PASS' => 'HOLD_REVIEW',
            $status('DATA_GATE') !== 'PASS' || $status('SOURCE_GATE') !== 'PASS' => 'HOLD_DATA',
            $status('INTENT_GATE') !== 'PASS' => 'HOLD_REVIEW',
            $status('DUPLICATION_GATE') !== 'PASS' => 'HOLD_DUPLICATION',
            collect($critical)->contains(fn ($g) => in_array($g['gate'], ['INDEX_CONTROL_GATE', 'MOBILE_GATE', 'ACCESSIBILITY_GATE', 'SCHEMA_GATE'], true)) => 'HOLD_TECHNICAL',
            $input['monetized_launch_requested'] && $status('DISCLOSURE_GATE') !== 'PASS' => 'HOLD_POLICY',
            count($critical) && collect($critical)->every(fn ($g) => in_array($g['gate'], ['EDITORIAL_GATE', 'UX_GATE', 'UNIQUE_VALUE_GATE'], true)) => 'READY_FOR_EDITORIAL_COMPLETION',
            count($critical) > 0 => 'HOLD_REVIEW',
            default => 'READY_FOR_FINAL_QA',
        };
        $explicit = isset($input['explicit_decision']);

        return ['candidate_id' => $input['candidate_id'], 'qa_version' => $this->reference()['qaVersion'], 'family' => $input['family'], 'gates' => $gates, 'blockers' => $blockers, 'decision' => $decision, 'INDEX_ELIGIBLE_NOW' => ! $explicit && $index, 'PUBLICATION_ELIGIBLE_NOW' => ! $explicit && $publication, 'MONETIZATION_ELIGIBLE_NOW' => ! $explicit && $monetization, 'LAUNCH_COHORT_ELIGIBLE' => ! $explicit && $index && $pass && $input['editorial_approval_verified'] && $input['route_prepared']];
    }

    public function requiresRecheck(array $changes): bool
    {
        return count(array_intersect($changes, ['CRITICAL_DATA', 'TEMPLATE', 'INTENT_CANONICAL', 'SOURCE_CONFLICT', 'SCHEMA', 'DISCLOSURE', 'MAJOR_EDITORIAL_REWRITE', 'LINK_TARGET', 'RIGHTS', 'VOLATILE_EXPIRY'])) > 0;
    }
}
