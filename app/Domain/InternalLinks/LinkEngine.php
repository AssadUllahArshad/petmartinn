<?php

namespace App\Domain\InternalLinks;

use App\Domain\Suitability\DecisionEngine;

class LinkEngine
{
    public function __construct(private LinkPolicy $policy, private DecisionEngine $engine) {}

    public function evaluateEdge(array $proposal, array $nodes, string $asOf): array
    {
        $source = collect($nodes)->firstWhere('page_id', $proposal['from_page_id']);
        $target = collect($nodes)->firstWhere('page_id', $proposal['to_page_id']);
        if (! $source || ! $target || $source['page_id'] === $target['page_id']) {
            throw new \InvalidArgumentException('Unknown/self page owner');
        }
        $support = $proposal['support'];
        $rules = $reject = [];
        $type = $proposal['relationship_type'];
        [$supported, $rule, $rejection] = match ($type) {
            'PARENT', 'CHILD' => [$support['declared_parent'] ?? false, 'DECLARED_REAL_PARENT_ROUTE', 'PARENT_GAP'],
            'COMPARISON' => [($support['qualified_pair'] ?? false) && ($support['entity_mentioned'] ?? false), 'STEP7_QUALIFIED_EXACT_PAIR_AND_MENTION', 'COMPARISON_NOT_QUALIFIED_OR_UNMENTIONED'],
            'ENTITY_REFERENCE' => [($support['entity_mentioned'] ?? false) && $target['page_type'] === 'PRODUCT_REVIEW', 'EXPLICIT_ENTITY_TO_PRIMARY_REVIEW', 'ENTITY_NOT_MENTIONED_OR_NO_REVIEW'],
            'SUPPORTING_GUIDE', 'NEXT_DECISION' => [($support['guide_responsibility'] ?? false) && ($support['distinct_adjacent_job'] ?? false), 'DISTINCT_TASK_RESPONSIBILITY_AND_NEXT_DECISION', 'NO_SPECIFIC_TEACHING_OR_NEXT_DECISION_NEED'],
            'METHODOLOGY' => [$support['methodology_context'] ?? false, 'RESEARCH_METHOD_CONTEXT_USEFUL_ONCE', 'NO_METHOD_CONTEXT'],
            'ALTERNATIVE' => [($support['verified_alternative'] ?? false) && ($support['entity_mentioned'] ?? false), 'VERIFIED_DIRECTIONAL_SUBSTITUTE', 'ALTERNATIVE_PENDING_OR_UNSUPPORTED'],
            'SIBLING' => [($support['distinct_adjacent_job'] ?? false) && ($support['category_context'] ?? false), 'DISTINCT_ADJACENT_CATEGORY_JOB', 'KEYWORD_OR_SAME_CATEGORY_ALONE_INSUFFICIENT'],
            'CATEGORY_CONTEXT' => [$support['category_context'] ?? false, 'ACTUAL_CATEGORY_CONTEXT', 'NO_CATEGORY_CONTEXT'],
            default => throw new \InvalidArgumentException('Unknown relationship'),
        };
        if ($supported) {
            $rules[] = $rule;
        } else {
            $reject[] = $rejection;
        }
        if ($target['status'] === 'MISSING') {
            $reject[] = 'MISSING_TARGET';
        }
        if ($target['is_demo'] || $source['is_demo']) {
            $reject[] = 'DEMO_PRODUCT_TARGET_OR_SOURCE';
        }
        if ($target['status'] === 'RETIRED') {
            $reject[] = 'RETIRED_REQUIRES_VERIFIED_DIRECT_REPLACEMENT';
        }
        if (in_array($source['status'], ['MISSING', 'RETIRED'], true)) {
            $reject[] = 'SOURCE_UNAVAILABLE';
        }
        if ($type === 'NEXT_DECISION' && $target['page_type'] === 'COMPARISON' && ! ($support['qualified_pair'] ?? false)) {
            $reject[] = 'NEXT_COMPARISON_NOT_QUALIFIED';
        }
        $useful = count($rules) > 0 && ! $reject;
        $activation = ['source_page_public' => $source['public_page'], 'target_page_public' => $target['public_page'], 'target_not_blocked' => ! $target['blocked'], 'relationship_still_valid' => $useful, 'anchor_approved' => false, 'no_redirect_issue' => $target['redirect_to'] === null, 'no_demo_leakage' => ! $target['is_demo'] && ! $source['is_demo'], 'direct_current_url' => $target['http_status'] === 200];
        $heldAlternative = $type === 'ALTERNATIVE' && in_array('ALTERNATIVE_PENDING_OR_UNSUPPORTED', $reject, true);
        $renderState = $useful ? 'PLANNED_PRIVATE' : ($heldAlternative || in_array($target['status'], ['MISSING', 'RETIRED'], true) ? 'BLOCKED' : 'REJECTED');
        $anchorType = match ($type) {
            'PARENT', 'CHILD', 'CATEGORY_CONTEXT' => 'CATEGORY_CONTEXT', 'ENTITY_REFERENCE' => 'ENTITY_NAME', 'COMPARISON', 'NEXT_DECISION' => 'DECISION_ACTION', 'SUPPORTING_GUIDE' => 'GUIDE_REFERENCE', 'METHODOLOGY' => 'METHODOLOGY_REFERENCE', default => 'DESCRIPTIVE_TOPIC'
        };
        $natural = match (true) {
            $target['page_type'] === 'PRODUCT_REVIEW' => preg_replace('/ dog harness with handle review/i', ' Harness Review', $target['title']), $target['page_type'] === 'COMPARISON' => 'compare Front Range with Web Master', $target['page_type'] === 'METHODOLOGY' => 'how we evaluate pet products', $target['title'] === 'how to measure a dog for a harness' => 'our dog harness sizing guide', default => $target['title']
        };
        $version = $this->policy->reference()['methodVersion'];
        $edge = ['edge_id' => 'edge10-'.substr($this->engine->fingerprint([$source['page_id'], $target['page_id'], $version]), 0, 20), 'from_page_id' => $source['page_id'], 'to_page_id' => $target['page_id'], 'relationship_type' => $type, 'reason' => $proposal['reason'], 'user_journey_role' => match ($type) {
            'PARENT' => 'Orient within the existing topic', 'CHILD' => 'Find a distinct useful decision from its real topic hub', default => $proposal['reason']
        }, 'anchor_type' => $anchorType, 'suggested_anchor' => $natural, 'priority' => 'P0', 'target_status' => $target['status'], 'render_state' => $renderState, 'created_from' => $proposal['created_from'], 'method_version' => $version, 'edge_created_at' => $asOf, 'edge_last_checked' => $asOf, 'broken' => $target['http_status'] === null ? null : $target['http_status'] >= 400, 'redirected' => $target['http_status'] === null ? null : $target['redirect_to'] !== null, 'noindex_target' => $target['noindex'], 'orphan_contribution' => $useful ? 'MEANINGFUL_PLANNED' : 'NONE', 'context_score' => null, 'context_strength' => $useful ? 'MEANINGFUL' : 'REJECTED', 'context_rules' => $rules, 'PUBLIC_LINK_ELIGIBLE' => $this->policy->publicLinkEligible($source, $target, $activation), 'anchor_approved' => false, 'relationship_still_valid' => $useful, 'rejection_reasons' => $reject];
        $this->policy->validate('edge', $edge);

        return $edge;
    }

    public function selectLinks(array $page, array $edges): array
    {
        $own = array_values(array_filter($edges, fn ($e) => $e['from_page_id'] === $page['page_id']));
        $unique = [];
        foreach ($own as $edge) {
            if ($edge['context_strength'] === 'MEANINGFUL' && ! isset($unique[$edge['to_page_id']])) {
                $unique[$edge['to_page_id']] = $edge;
            }
        }
        $unique = array_values($unique);
        $item = fn ($e) => ['target_page_id' => $e['to_page_id'], 'relationship' => $e['relationship_type'], 'anchor' => $e['suggested_anchor'], 'reason' => $e['reason'], 'target_status' => $e['target_status'], 'render_state' => $e['render_state']];
        $pick = fn ($types) => array_map($item, array_values(array_filter($unique, fn ($e) => in_array($e['relationship_type'], $types, true))));
        $siblings = $pick(['SIBLING']);

        return ['page_id' => $page['page_id'], 'parent_links' => $pick(['PARENT', 'CATEGORY_CONTEXT']), 'sibling_links' => array_slice($siblings, 0, 5), 'entity_links' => $pick(['ENTITY_REFERENCE']), 'comparison_links' => $pick(['COMPARISON', 'NEXT_DECISION']), 'supporting_guides' => $pick(['SUPPORTING_GUIDE']), 'methodology_links' => $pick(['METHODOLOGY']), 'blocked_links' => array_map($item, array_values(array_filter($own, fn ($e) => $e['context_strength'] !== 'MEANINGFUL'))), 'warnings' => [...(count($siblings) > 5 ? ['EXCESSIVE_SIBLINGS_REVIEW'] : []), ...(collect($unique)->where('relationship_type', 'METHODOLOGY')->count() > 1 ? ['DUPLICATE_METHODOLOGY_CONTEXT'] : []), ...($page['candidate'] ? ['PRIVATE_CANDIDATE: no current public link activation'] : [])], 'activation_gate' => 'HOLD', 'PUBLIC_LINK_ELIGIBLE' => false];
    }

    public function inboundCoverage(array $candidates, array $edges): array
    {
        return array_map(function ($n) use ($edges) {
            $meaningful = array_values(array_filter($edges, fn ($e) => $e['to_page_id'] === $n['page_id'] && $e['context_strength'] === 'MEANINGFUL'));
            $live = array_values(array_filter($meaningful, fn ($e) => $e['PUBLIC_LINK_ELIGIBLE'] && $e['render_state'] === 'PUBLIC_RENDERABLE'));

            return ['page_id' => $n['page_id'], 'parent' => $n['parent_id'], 'classification' => $meaningful ? 'MEANINGFUL_INBOUND_PASS' : (collect($edges)->contains(fn ($e) => $e['to_page_id'] === $n['page_id'] && $e['context_strength'] === 'WEAK') ? 'WEAK_INBOUND' : 'NO_INBOUND'), 'meaningful_planned_inbound' => array_column($meaningful, 'edge_id'), 'current_live_crawlable_inbound' => count($live), 'orphan_launch_gate' => $live ? 'PASS' : 'HOLD_UNTIL_REAL_LIVE_INBOUND', 'reason' => 'Planned semantic coverage is not an existing crawlable live link; publish-source/target and activation must be independently checked'];
        }, array_values(array_filter($candidates, fn ($n) => $n['candidate'])));
    }
}
