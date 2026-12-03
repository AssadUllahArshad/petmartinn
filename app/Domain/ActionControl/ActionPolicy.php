<?php

namespace App\Domain\ActionControl;

use App\Domain\Evidence\TruthPolicy;

class ActionPolicy
{
    public const RESOLVERS = ['CODE', 'RESEARCH', 'EDITOR', 'OWNER', 'POLICY', 'IMAGE_RIGHTS', 'PRODUCTION_LIBRARY', 'EXTERNAL_EVIDENCE', 'PROFESSIONAL_REVIEW'];

    public const STATUSES = ['OPEN', 'READY_FOR_HUMAN', 'READY_FOR_EXTERNAL_CHECK', 'READY_FOR_RESEARCH', 'PARTIAL', 'BLOCKED_DEPENDENCY', 'RESOLVED'];

    public function validateGraph(array $actions): bool
    {
        $map = [];
        foreach ($actions as $action) {
            $id = $action['action_id'];
            if (isset($map[$id])) {
                throw new \InvalidArgumentException('Duplicate action');
            }$map[$id] = $action;
        }
        $visiting = [];
        $done = [];
        $visit = function (string $id) use (&$visit, &$visiting, &$done, $map): void {
            if (isset($visiting[$id])) {
                throw new \InvalidArgumentException('Dependency cycle');
            }
            if (isset($done[$id])) {
                return;
            }
            if (! isset($map[$id])) {
                throw new \InvalidArgumentException('Missing dependency');
            }
            $visiting[$id] = true;
            foreach ($map[$id]['dependencies'] as $dependency) {
                $visit($dependency);
            }
            unset($visiting[$id]);
            $done[$id] = true;
        };
        foreach (array_keys($map) as $id) {
            $visit($id);
        }

        return true;
    }

    public function resolveAction(array $action, array $decision, array $all, string $asOf): array
    {
        $this->validateGraph($all);
        if (trim($decision['actor']) === '' || $decision['role'] !== $action['primary_resolver'] || trim($decision['notes']) === '' || ! in_array($action['action_id'], $decision['scope'], true)) {
            throw new \InvalidArgumentException('Actor, authorized resolver, scope and notes required');
        }
        $at = app(TruthPolicy::class)->timestamp($decision['timestamp']);
        $now = app(TruthPolicy::class)->timestamp($asOf);
        if ($at === null || $now === null || $at > $now) {
            throw new \InvalidArgumentException('Invalid decision time');
        }
        if (! count($decision['evidence']) || collect($decision['evidence'])->contains(fn ($e) => trim($e['source']) === '' || ! preg_match('/^[a-f0-9]{64}$/D', $e['sha256']))) {
            throw new \InvalidArgumentException('Evidence required');
        }
        if (! in_array($decision['decision'], ['ACCEPT', 'REJECT'], true)) {
            throw new \InvalidArgumentException('Explicit decision required');
        }
        if ($decision['decision'] === 'ACCEPT' && collect($action['dependencies'])->contains(fn ($id) => data_get(collect($all)->firstWhere('action_id', $id), 'status') !== 'RESOLVED')) {
            throw new \InvalidArgumentException('Dependencies unresolved');
        }

        return ['action' => array_replace($action, ['status' => $decision['decision'] === 'ACCEPT' ? 'RESOLVED' : 'OPEN']), 'audit' => [...$decision, 'action_id' => $action['action_id']], 'rerun_dependent_gates' => true, 'publication_authorized' => false];
    }

    public function reentry(array $flags): string
    {
        return match (true) {
            $flags['longTerm'] => 'LONG_TERM_HOLD',$flags['nonhumanCritical'] > 0 => 'BLOCKED_CRITICAL',! $flags['productionConfirmed'] => 'EXTERNAL_CONFIRMATION_REQUIRED',! $flags['packetComplete'] || ! $flags['rolesResolved'] => 'RESEARCH_COMPLETE_EDITOR_REQUIRED',! $flags['editorApproved'] => 'READY_FOR_EDITOR',! $flags['ownerLaunchApproved'] => 'OWNER_ACTION_REQUIRED',default => $flags['technicalPassed'] ? 'READY_FOR_FINAL_QA' : 'BLOCKED_CRITICAL'
        };
    }

    private function normalized(string $value): string
    {
        $value = \Normalizer::normalize($value, \Normalizer::FORM_KC);
        if ($value === false) {
            throw new \InvalidArgumentException('Invalid identity text');
        }

        return preg_replace('/[\s\x{FEFF}]+/u', ' ', mb_strtolower(preg_replace('/^[\s\x{FEFF}]+|[\s\x{FEFF}]+$/u', '', $value), 'UTF-8'));
    }

    public function matchingKeys(array $identity): array
    {
        $unique = function (array $ids): array {
            $ids = array_values(array_unique($ids, SORT_STRING));
            sort($ids, SORT_STRING);

            return $ids;
        };

        return ['exact_url' => $identity['url'] ?? null, 'normalized_slug' => ! empty($identity['slug']) ? trim($this->normalized($identity['slug']), '/') : null, 'product_identity' => $identity['productIdentity'] ?? null, 'brand_model' => ! empty($identity['brandModel']) ? $this->normalized($identity['brandModel']) : null, 'title' => ! empty($identity['title']) ? $this->normalized($identity['title']) : null, 'canonical_query' => ! empty($identity['query']) ? $this->normalized($identity['query']) : null, 'intent_group' => $identity['intentGroup'] ?? null, 'source_ids' => $unique($identity['sourceIds'] ?? []), 'legacy_research_ids' => $unique($identity['legacyIds'] ?? [])];
    }

    public function proposeMatches(array $local, array $production): array
    {
        $a = $this->matchingKeys($local);
        $matches = [];
        foreach ($production as $p) {
            $b = $this->matchingKeys($p);
            $same = fn ($key) => $a[$key] !== null && $a[$key] === $b[$key];
            $exact = array_values(array_filter(['exact_url', 'normalized_slug', 'product_identity'], $same));
            $legacy = array_values(array_intersect($a['legacy_research_ids'], $b['legacy_research_ids']));
            $corroborating = array_values(array_filter(['brand_model', 'title', 'canonical_query', 'intent_group'], $same));
            $sources = array_values(array_intersect($a['source_ids'], $b['source_ids']));
            if (count($exact) || count($legacy) || count($corroborating) || count($sources)) {
                $matches[] = ['production_id' => $p['id'], 'exact_keys' => $exact, 'legacy_ids' => $legacy, 'corroborating' => $corroborating, 'source_ids' => $sources, 'decision' => 'MANUAL_REVIEW', 'automatic_mutation' => false];
            }
        }

        return $matches;
    }
}
